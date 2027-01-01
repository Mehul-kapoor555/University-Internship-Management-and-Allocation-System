"""
Applicant Ranking Engine — for one offer, rank the students who applied.

Same four signals as recommendation_engine.py, but the perspective is inverted:
  - anchor text is the offer description
  - candidate texts are the students' competency descriptions
  - skill_depth measures how far each applicant sits above the required minimums
  - academic_affinity is the same formula, and works harder here: the offer is
    fixed, so it asks who has the best grades in coursework related to THIS offer
  - preference_match does not apply here (it is a student-side signal), so the
    fourth term is distinctiveness: how scarce an applicant's skills are inside
    this offer's own applicant pool

Writes results to applicant_rankings table (see migration below).
Usage: python applicant_ranking_engine.py --offer-id 3
"""

import argparse
import json
import sys
import time
from datetime import date
from typing import Optional

import mysql.connector

import semantic_engine

from config import DB_CONFIG, PROF_RANK

# A10. The poster side shares three terms with the student side and differs only
# in the fourth: the student gets preference_match, the poster gets
# distinctiveness. They add up to 1.00.
#
# skill_depth carries the most weight here on purpose - a poster ranking twelve
# applicants cares most about who is strongest against what the offer asked for.
#
# recency_bonus is GONE, not reweighted. It gave the newest applicant 1.0 and the
# oldest 0.0, so it penalised students for applying early. It should never have
# existed.
WEIGHT_SEMANTIC        = 0.25
WEIGHT_SKILL_DEPTH     = 0.35
WEIGHT_ACADEMIC        = 0.25
WEIGHT_DISTINCTIVENESS = 0.15

# PROF_RANK lives in config.py, shared with the other engines.


def load_offer(cur, offer_id: int) -> Optional[dict]:
    cur.execute("""
        SELECT o.id, o.title, o.description, o.domain, o.min_cfu, o.required_program
        FROM internship_offers o
        WHERE o.id = %s
    """, (offer_id,))
    offer = cur.fetchone()
    if not offer:
        return None

    cur.execute("""
        SELECT skill_id, importance, minimum_proficiency
        FROM offer_skills WHERE offer_id = %s
    """, (offer_id,))
    offer['skills'] = cur.fetchall()
    return offer


def load_applicants(cur, offer_id: int) -> list:
    # Only this cycle's applicants. An offer can stay open across cycles, and
    # without the cycle filter it would be scored against applicants from an
    # earlier cycle as well. The subquery mirrors activeCycleId() in PHP.
    cur.execute("""
        SELECT a.id AS application_id, a.status, a.applied_at, a.cover_letter,
               s.id AS student_id, s.matricola, s.program, s.total_cfu,
               s.competency_description,
               u.first_name, u.last_name
        FROM applications a
        JOIN students s ON s.id = a.student_id
        JOIN users u ON u.id = s.user_id
        WHERE a.offer_id = %s AND a.status != 'withdrawn'
          AND a.cycle_id = (
              SELECT id FROM academic_cycles
              WHERE is_active = 1 ORDER BY id DESC LIMIT 1
          )
        ORDER BY a.applied_at ASC
    """, (offer_id,))
    applicants = cur.fetchall()

    for app in applicants:
        cur.execute("SELECT skill_id, proficiency FROM student_skills WHERE student_id = %s",
                    (app['student_id'],))
        app['skills'] = {r['skill_id']: r['proficiency'] for r in cur.fetchall()}

        # Exam names as well as grades. academic_affinity weighs each grade by
        # how related that exam is to this offer, so the name is the whole point.
        cur.execute("""
            SELECT exam_name, grade FROM academic_records
            WHERE student_id = %s AND verified_by_user_id IS NOT NULL
              AND grade IS NOT NULL AND exam_name IS NOT NULL
            ORDER BY exam_name ASC
        """, (app['student_id'],))
        app['exams'] = []
        for r in cur.fetchall():
            value = parse_grade(r['grade'])
            if value is not None:
                app['exams'].append({'exam_name': r['exam_name'], 'grade_value': value})

        app['avg_grade'] = (
            sum(e['grade_value'] for e in app['exams']) / len(app['exams'])
            if app['exams'] else None
        )

    return applicants


def parse_grade(raw):
    """
    Italian exam grades: 18 to 30, and '30L' for 30 e lode.

    The old code did `float(grade.split('/')[0])` alone, so every '30L' raised
    ValueError and was silently discarded - throwing away the best mark in the
    table. '30L' maps to 30 here, not 31; the normalisation clips at 1.0 anyway.

    Deliberately identical to the copy in recommendation_engine.py. The two
    engines stay standalone scripts that share nothing but config.py, and making
    them import from each other to save nine lines is not worth the coupling.
    """
    if raw is None:
        return None
    text = str(raw).split('/')[0].strip().upper()
    if text.endswith('L'):
        text = text[:-1].strip()
    try:
        return float(text)
    except ValueError:
        return None


def skill_depth(offer: dict, applicant: dict) -> float:
    """
    A10. How far ABOVE each required minimum the applicant sits, plus how many of
    the preferred skills they hold. Identical to the student side.

    Replaces `skill_coverage`, which counted whether they had the required skills
    at all - a question the eligibility gate already answers, so it came back 1.0
    for every applicant and separated nobody.

        offer asks beginner, applicant advanced      -> 1.00
        offer asks beginner, applicant intermediate  -> 0.50
        offer asks beginner, applicant beginner      -> 0.00
        offer asks advanced, applicant advanced      -> 0.00  (no room above)

    An offer whose required skills all ask for `advanced` therefore scores 0.00
    on the required half for its whole pool. Since every applicant gets the same
    number, it reorders nothing, and the preferred half still separates them.

    Required to preferred stays 1.0 to 0.3, the ratio skill_coverage already
    used, so no new weight is invented here.
    """
    if not offer['skills']:
        return 1.0

    total = 0.0
    max_total = 0.0
    top_rank = max(PROF_RANK.values())

    for req in offer['skills']:
        min_needed = PROF_RANK[req['minimum_proficiency']]
        stu_level = PROF_RANK.get(applicant['skills'].get(req['skill_id']), 0)

        if req['importance'] == 'required':
            max_total += 1.0
            if stu_level >= min_needed and stu_level > 0:
                room = top_rank - min_needed
                if room > 0:
                    total += (stu_level - min_needed) / room
        else:
            max_total += 0.3
            if stu_level >= min_needed and stu_level > 0:
                total += 0.3
            elif stu_level > 0:
                total += 0.1

    return total / max_total if max_total > 0 else 1.0


def academic_affinity(applicant: dict, exam_vectors, offer_vector) -> float:
    """
    A10. The applicant's grades, each weighted by how related that exam is to
    this offer.

        affinity = sum(relatedness * grade) / sum(relatedness)

    Replaces `academic_fit`, which was 0.6 * cfu_margin + 0.4 * grade_qual. Both
    halves read only the student, and once A2 fixed min_cfu at one constant the
    whole term was student-only - the same number against every offer.

    This term works harder on the poster side than the student side, and that is
    not an accident. The offer is fixed here, so the question becomes "who has the
    best grades in coursework related to THIS offer" - a real quality signal -
    where on the student side it is closer to a grade average.

    Returns 0.0 when there is nothing to measure, matching what D-11 settled for
    distinctiveness with an empty denominator.
    """
    exams = applicant.get('exams') or []
    if not exams or exam_vectors is None or len(exam_vectors) == 0:
        return 0.0

    weighted = 0.0
    total_relatedness = 0.0
    for exam, vector in zip(exams, exam_vectors):
        relatedness = max(0.0, semantic_engine.similarity(vector, offer_vector))
        grade = max(0.0, min(1.0, (exam['grade_value'] - 18.0) / 12.0))
        weighted += relatedness * grade
        total_relatedness += relatedness

    if total_relatedness == 0.0:
        return 0.0
    return weighted / total_relatedness


def distinctiveness_scores(offer: dict, applicants: list) -> dict:
    """
    A10 and D-11. How scarce this applicant's skills are inside THIS offer's own
    applicant pool. Replaces recency_bonus, which is deleted.

        rarity(skill)   = 1 - (applicants holding it / applicants in pool)
        total_rarity    = sum of rarity over every skill the offer asks for
        distinctiveness = sum of rarity of the asked-for skills held / total_rarity

    Measured over the skills the offer asks for - required AND preferred - and
    nothing else. Computed for the whole pool at once because every value depends
    on everyone else; returns {student_id: score}.

    Two things fall out of the arithmetic with no special case written for them:

      Required skills always score zero. Everyone through the gate holds them, so
      holders / pool is 1, so rarity is 0. No exception is coded for this.

      A preferred skill the whole pool happens to hold also collapses to zero, so
      the term can never reward something everybody has.

    "Holds the skill" means at ANY level. Proficiency is deliberately ignored:
    skill_depth is the term that measures how good, this one measures which. That
    split is what makes them worth having as two terms rather than one.

    When total_rarity is 0 every applicant scores 0.0. D-11 chose 0 over a
    neutral 0.5 for two reasons - a constant added to the whole pool leaves the
    order identical either way, and 0 is true, where 0.5 would assert "average
    distinctiveness" about a measure that does not apply. Two routes reach it,
    both real: an offer with required skills and no preferred ones, and a pool
    where everyone happens to hold every preferred skill.
    """
    pool_size = len(applicants)
    if pool_size == 0 or not offer['skills']:
        return {a['student_id']: 0.0 for a in applicants}

    asked_for = [s['skill_id'] for s in offer['skills']]

    rarity = {}
    for skill_id in asked_for:
        holders = sum(1 for a in applicants if skill_id in a['skills'])
        rarity[skill_id] = 1.0 - (holders / pool_size)

    total_rarity = sum(rarity.values())
    if total_rarity == 0.0:
        return {a['student_id']: 0.0 for a in applicants}

    out = {}
    for a in applicants:
        held = sum(rarity[s] for s in asked_for if s in a['skills'])
        out[a['student_id']] = held / total_rarity
    return out


def make_explanation(final, sem, depth, acad, matched, required_total, applicant) -> str:
    parts = []

    # Band cutoffs, moved for the new formula.
    #
    # They were 0.75 / 0.55 / 0.35, set for the OLD formula. The new terms do not
    # reach as high, so those cutoffs would have labelled a perfectly good list
    # "Moderate" and "Weak" from top to bottom. The numbers do not affect the
    # ranking ORDER at all - they only choose which sentence the reader sees.
    #
    # Where the new formula actually lands, term by term:
    #
    #   semantic           0.15 - 0.55   MiniLM cosine on short descriptions
    #   skill_depth        0.00 - 0.75   measured on the D-11 pool: 0.10 to 0.69
    #   academic_affinity  0.70 - 0.95   grade-weighted, and seed grades cluster 26-30
    #   preference_match   0.00 - 1.00   0.50 for anyone who skipped the form
    #   distinctiveness    0.00 - 1.00   most applicants sit near 0, a few at 1
    #
    # Weighted out, both sides run roughly 0.22 to 0.76 with the middle near
    # 0.45. So: strong 0.62+, good 0.46+, moderate 0.32+, weak below.
    #
    # THESE ARE ESTIMATES, NOT MEASUREMENTS. Nothing can measure the real spread
    # until the engines have run against the real data. They are three numbers in
    # one function: if the words still read wrong after a full cycle, change them
    # here and nowhere else.

    # Kept identical to the student side on purpose. If the two disagreed about
    # what "Strong" means, a student and the poster looking at the same pairing
    # would read two different verdicts from the same system.
    if final >= 0.62:
        parts.append("Strong candidate.")
    elif final >= 0.46:
        parts.append("Good fit.")
    elif final >= 0.32:
        parts.append("Moderate fit — worth reviewing.")
    else:
        parts.append("Weak fit against requirements.")
    if required_total > 0:
        parts.append(f"Meets {matched}/{required_total} required skills.")
    if sem >= 0.60:
        parts.append("Description aligns well with the offer.")
    return " ".join(parts)


def run(offer_id: int) -> dict:
    started = time.time()

    conn = mysql.connector.connect(**DB_CONFIG)
    cur = conn.cursor(dictionary=True)

    offer = load_offer(cur, offer_id)
    if not offer:
        cur.close(); conn.close()
        return {'error': f'Offer {offer_id} not found'}

    applicants = load_applicants(cur, offer_id)
    if not applicants:
        cur.execute("DELETE FROM applicant_rankings WHERE offer_id = %s", (offer_id,))
        conn.commit(); cur.close(); conn.close()
        return {'offer_id': offer_id, 'applicants_ranked': 0,
                'duration_ms': int((time.time() - started) * 1000)}

    # Semantic pass
    offer_text = (offer['description'] or '') + ' ' + (offer['domain'] or '') + ' ' + (offer['title'] or '')
    applicant_texts = [(a['competency_description'] or f"Student in {a['program']}") for a in applicants]
    sem_scores = semantic_engine.similarity_matrix(offer_text, applicant_texts)

    # The offer's own vector, for academic_affinity to measure exams against.
    offer_vector = semantic_engine.encode([offer_text])[0]

    # Every applicant's exam names in ONE encode call, then sliced back apart.
    # One call per applicant would load nothing extra but would pay the batching
    # overhead a dozen times over for no reason.
    all_exam_names = []
    exam_slices = []
    for a in applicants:
        begin = len(all_exam_names)
        all_exam_names.extend(e['exam_name'] for e in a['exams'])
        exam_slices.append((begin, len(all_exam_names)))
    all_exam_vectors = semantic_engine.encode(all_exam_names) if all_exam_names else []

    # Scarcity is a property of the whole pool, so it is computed once for
    # everybody rather than per applicant.
    distinct_by_student = distinctiveness_scores(offer, applicants)

    # Compute scores
    computed = []
    for i, app in enumerate(applicants):
        sem = max(0.0, min(1.0, sem_scores[i]))
        begin, finish = exam_slices[i]
        depth = skill_depth(offer, app)
        acad = academic_affinity(app, all_exam_vectors[begin:finish], offer_vector)
        distinct = distinct_by_student.get(app['student_id'], 0.0)
        final = (WEIGHT_SEMANTIC * sem + WEIGHT_SKILL_DEPTH * depth
                 + WEIGHT_ACADEMIC * acad + WEIGHT_DISTINCTIVENESS * distinct)

        required_total = sum(1 for s in offer['skills'] if s['importance'] == 'required')
        matched = sum(
            1 for s in offer['skills']
            if s['importance'] == 'required'
            and PROF_RANK.get(app['skills'].get(s['skill_id']), 0) >= PROF_RANK[s['minimum_proficiency']]
        )
        explanation = make_explanation(final, sem, depth, acad, matched, required_total, app)

        computed.append({
            'application_id': app['application_id'],
            'student_id': app['student_id'],
            'sem': round(sem, 5), 'depth': round(depth, 4),
            'acad': round(acad, 4), 'distinct': round(distinct, 4),
            'final': round(final, 4), 'explanation': explanation,
        })

    computed.sort(key=lambda x: x['final'], reverse=True)

    # Persist
    cur.execute("DELETE FROM applicant_rankings WHERE offer_id = %s", (offer_id,))
    for rank, c in enumerate(computed, start=1):
        # Three of these columns were renamed by migration 025: coverage_score ->
        # skill_depth_score, academic_score -> academic_affinity_score, and
        # recency_score -> distinctiveness_score. semantic_score kept its name,
        # because that term survived the rewrite unchanged.
        cur.execute("""
            INSERT INTO applicant_rankings
              (offer_id, application_id, student_id, semantic_score, skill_depth_score,
               academic_affinity_score, distinctiveness_score, final_score,
               rank_position, explanation)
            VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
        """, (offer_id, c['application_id'], c['student_id'], c['sem'], c['depth'],
              c['acad'], c['distinct'], c['final'], rank, c['explanation']))

    conn.commit()
    cur.close()
    conn.close()

    return {'offer_id': offer_id, 'applicants_ranked': len(computed),
            'duration_ms': int((time.time() - started) * 1000)}


def run_all(offer_ids: list) -> dict:
    """
    Rank the applicants of several offers inside ONE python process.

    Same reason as the student side: starting python and loading MiniLM costs
    15-20 seconds, ranking one offer costs milliseconds. semantic_engine keeps
    the model in a module-level variable, so the loop below loads it once
    instead of once per offer.

    Each offer is still ranked by run() above. The ranking itself is unchanged.
    """
    started = time.time()
    done = []
    failures = []

    for offer_id in offer_ids:
        try:
            result = run(offer_id)
        except Exception as exc:
            result = {'error': str(exc)}

        if 'error' in result:
            # Reported, not hidden. One bad offer does not stop the rest.
            failures.append('offer %d: %s' % (offer_id, result['error']))
        else:
            done.append(offer_id)

    return {
        'offers_processed': len(done),
        'offers_failed': len(failures),
        'failures': failures,
        'duration_ms': int((time.time() - started) * 1000),
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    # One offer. Used by the applicants and rank-applicants pages.
    parser.add_argument('--offer-id', type=int)
    # Many offers in one run. Used by includes/auto_ranking.php.
    parser.add_argument('--offer-ids', type=str)
    args = parser.parse_args()

    if args.offer_ids:
        ids = [int(part) for part in args.offer_ids.split(',') if part.strip() != '']
        result = run_all(ids)
    elif args.offer_id is not None:
        result = run(args.offer_id)
    else:
        result = {'error': 'Give --offer-id or --offer-ids'}

    print(json.dumps(result))