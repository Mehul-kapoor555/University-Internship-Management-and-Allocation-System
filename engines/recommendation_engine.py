"""
Recommendation Engine — computes ranked internship recommendations for a student.

Pipeline:
  1. Load student data + all open offers from MySQL
  2. Eligibility gate (deterministic boolean filter)
  3. Skill depth score (our formula, feeds off ESCO skills)
  4. Academic fit score (our formula, uses verified academic records)
  5. Preference alignment score (our formula, deterministic rules)
  6. Semantic similarity score (Cat-2: uses MiniLM via semantic_engine)
  7. Weighted final score = 0.30 * semantic + 0.25 * skill_depth
                          + 0.20 * academic_affinity + 0.25 * preference_match
  8. Write ranked scores + competency gaps to DB

Usage: python recommendation_engine.py --student-id 6
"""

import argparse
import json
import sys
import time
from typing import Dict, List, Tuple, Optional

import mysql.connector

import semantic_engine

from config import DB_CONFIG, MIN_CFU, PROF_RANK


# Weights for the final scoring formula. Documented in the report.
#
# A9. Four terms, and three of the four are new. They add up to 1.00.
#
#   semantic           unchanged - MiniLM cosine, the student's own words
#                      against the offer's text.
#   skill_depth        replaces `coverage`. Coverage asked "does the student
#                      have the required skills", which the eligibility gate now
#                      guarantees - it was 1.0 for every student it ever scored.
#   academic_affinity  replaces `academic_fit`. That term divided by the offer's
#                      min_cfu; with min_cfu a single constant, both halves of it
#                      depended only on the student, so it added the same number
#                      to every offer in a list and could not reorder anything.
#   preference_match   replaces `preference_alignment`, which read ONLY the offer
#                      and so handed every student in the system the same bonus.
#                      It is a match now: the student's stated wants against this
#                      offer's real attributes.
WEIGHT_SEMANTIC    = 0.30
WEIGHT_SKILL_DEPTH = 0.25
WEIGHT_ACADEMIC    = 0.20
WEIGHT_PREFERENCE  = 0.25

# PROF_RANK and MIN_CFU now live in config.py, so the engines, and anything
# else that has to rank a proficiency, all read the same ladder.


# ============================================================
# DATA LOADING
# ============================================================

def load_student(cur, student_id: int) -> Optional[dict]:
    cur.execute("""
        SELECT s.id, s.matricola, s.program, s.total_cfu, s.competency_description,
               u.first_name, u.last_name
        FROM students s
        JOIN users u ON u.id = s.user_id
        WHERE s.id = %s AND s.registration_status = 'approved'
    """, (student_id,))
    row = cur.fetchone()
    if not row:
        return None

    # Student's own skills
    cur.execute("""
        SELECT skill_id, proficiency FROM student_skills WHERE student_id = %s
    """, (student_id,))
    row['skills'] = {r['skill_id']: r['proficiency'] for r in cur.fetchall()}

    # Every verified exam, name and grade. academic_affinity needs the names,
    # because it weighs each grade by how related that exam is to the offer -
    # which is the whole difference between it and a flat grade average.
    cur.execute("""
        SELECT exam_name, grade FROM academic_records
        WHERE student_id = %s AND verified_by_user_id IS NOT NULL
          AND grade IS NOT NULL AND exam_name IS NOT NULL
        ORDER BY exam_name ASC
    """, (student_id,))
    row['exams'] = []
    for r in cur.fetchall():
        value = parse_grade(r['grade'])
        if value is not None:
            row['exams'].append({'exam_name': r['exam_name'], 'grade_value': value})

    row['avg_grade'] = (
        sum(e['grade_value'] for e in row['exams']) / len(row['exams'])
        if row['exams'] else None
    )

    # The student's stated preferences. Absent is normal: the row only exists
    # once they have saved the form, and preference_match reads a missing
    # profile as "no preference stated" rather than as zeros.
    cur.execute("""
        SELECT pay, work_mode, preferred_city, setting, domain_1, domain_2
        FROM student_preference_profile
        WHERE student_id = %s
    """, (student_id,))
    row['preferences'] = cur.fetchone()

    return row


def parse_grade(raw) -> Optional[float]:
    """
    Italian exam grades: 18 to 30, and '30L' for 30 e lode.

    The old code did `float(grade.split('/')[0])` and nothing else, so every
    '30L' raised ValueError and was dropped on the floor - which silently threw
    away the best mark in the table, 16 rows of it in the current seed. Any term
    that reads grades has to handle it.

    '30L' maps to 30, not 31. The normalisation below clips at 1.0 anyway, so
    lode and a plain 30 land in the same place; this keeps the value inside the
    scale the rest of the code assumes.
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


def load_open_offers(cur) -> List[dict]:
    cur.execute("""
        SELECT o.id, o.title, o.description, o.domain, o.type, o.capacity, o.filled,
               o.min_cfu, o.required_program, o.duration_months, o.is_paid,
               o.is_remote, o.location, o.stipend_monthly
        FROM internship_offers o
        WHERE o.status = 'open'
    """)
    offers = cur.fetchall()

    if not offers:
        return []

    offer_ids = tuple(o['id'] for o in offers)
    placeholders = ','.join(['%s'] * len(offer_ids))
    # `s.name` is joined in because the eligibility gate now reports WHICH skill
    # blocked an offer, and "skill 412" is not something a student can act on.
    # Ordered so that the reason a student reads is the same on every run
    # instead of depending on row order.
    cur.execute(f"""
        SELECT os.offer_id, os.skill_id, os.importance, os.minimum_proficiency,
               s.name
        FROM offer_skills os
        JOIN skills s ON s.id = os.skill_id
        WHERE os.offer_id IN ({placeholders})
        ORDER BY os.importance ASC, s.name ASC
    """, offer_ids)
    skills_by_offer = {}
    for r in cur.fetchall():
        skills_by_offer.setdefault(r['offer_id'], []).append(r)
    for o in offers:
        o['skills'] = skills_by_offer.get(o['id'], [])
    return offers


# ============================================================
# STAGE 1 — Eligibility gate (deterministic)
# ============================================================

def is_eligible(student: dict, offer: dict) -> Tuple[bool, Optional[str]]:
    """
    Deterministic boolean predicate. Returns (eligible, reason_if_not).
    This is NOT a scoring signal — it's a hard filter. Ineligible offers
    are dropped entirely, not just downranked.

    TWO RULES, AND NOTHING ELSE.

      1. CREDITS. One faculty-wide floor, MIN_CFU in config.py. An offer cannot
         set its own any more.

      2. REQUIRED SKILLS. The student must hold EVERY skill the offer marks
         'required', at or above the level the offer asks for. One missing or
         under-level required skill blocks the offer outright. Preferred skills
         never block anything — they only move the score.

    WHAT WAS REMOVED, AND WHY.

      Occupancy. "Offer already filled" used to be an eligibility reason. It is
      not a fact about the student, it changes the moment somebody accepts or
      withdraws, and it was being written into a cache as though it were
      permanent — so a student could be told for the rest of the cycle that an
      offer was full when it no longer was. A full offer is status='closed' and
      load_open_offers() never loads it, so hiding it was never this function's
      job in the first place.

      Programme. Every offer is open to every programme. A student still HAS a
      programme, the way they have a name, but it gates nothing.

      Deadlines. Already gone, and still gone: the coordinator controls whether
      applications are open through the cycle state machine (APPLICATIONS_OPEN),
      so a wall-clock date is not an eligibility rule here.

    The reason strings are written to be read by a student on the offer page, so
    they name the skill and the level rather than describing a rule.
    """
    if student['total_cfu'] < MIN_CFU:
        return False, f"Credits too low ({student['total_cfu']} of {MIN_CFU} needed)"

    for req in offer['skills']:
        if req['importance'] != 'required':
            continue

        needed = PROF_RANK[req['minimum_proficiency']]
        held_level = student['skills'].get(req['skill_id'])
        held = PROF_RANK.get(held_level, 0)

        if held == 0:
            return False, (f"Missing required skill: {req['name']} "
                           f"({req['minimum_proficiency']} needed)")
        if held < needed:
            return False, (f"{req['name']} needs {req['minimum_proficiency']}, "
                           f"you have {held_level}")

    return True, None


def required_skill_gaps(student: dict, offer: dict) -> List[dict]:
    """
    A12. Every required skill this student is short of for this offer - all of
    them, not just the first.

    `is_eligible` stops at the first blocker, because a verdict only needs one
    reason. The gap report needs the whole list: "you need Docker at
    intermediate" is useful, and "you need Docker at intermediate and Kubernetes
    at advanced" is twice as useful, while being told one missing skill at a
    time across three visits is not.

    Skills only. A student under the credit floor has no skill gap to report,
    and `competency_gaps.skill_id` cannot be null - the credits case is carried
    by `eligibility.reason`, which already spells out the shortfall.

    The rule here must stay in step with `is_eligible`. Both read required
    skills at the offer's minimum level and nothing else.
    """
    gaps = []
    for req in offer['skills']:
        if req['importance'] != 'required':
            continue
        needed = PROF_RANK[req['minimum_proficiency']]
        held = PROF_RANK.get(student['skills'].get(req['skill_id']), 0)
        if held == 0:
            gaps.append({'skill_id': req['skill_id'], 'gap_type': 'missing'})
        elif held < needed:
            gaps.append({'skill_id': req['skill_id'], 'gap_type': 'insufficient'})
    return gaps


# ============================================================
# STAGE 2 - Skill depth (our formula, uses ESCO IDs)
# ============================================================

def skill_depth_score(student: dict, offer: dict) -> Tuple[float, List[dict]]:
    """
    A9. How far ABOVE each required minimum the student sits, plus how many of
    the offer's preferred skills they hold.

    This replaces `coverage`, which counted whether the student had the required
    skills at all. Under the eligibility gate that question is already answered
    before this function runs - every student who reaches it holds every required
    skill at or above the minimum - so coverage returned 1.0 every single time
    and could not tell two students apart.

    What still varies is the headroom:

        offer asks beginner, student is advanced      -> 1.00  (two levels clear)
        offer asks beginner, student is intermediate  -> 0.50
        offer asks beginner, student is beginner      -> 0.00  (exactly at the bar)
        offer asks advanced, student is advanced      -> 0.00  (nothing above advanced)

    The last line is worth reading twice. An offer whose required skills all ask
    for `advanced` has no headroom to measure, so the required half of this term
    is 0.00 for everybody who applies to it. That is not a bug and it is not
    patched over here: the preferred half still separates people, and a term that
    gives the same number to the whole pool changes no ranking.

    Required against preferred stays at 1.0 to 0.3 - the exact ratio the coverage
    function used. Keeping the project's existing ratio means this rewrite
    invents no new weight that nobody agreed to.

    Also returns gaps for the competency report. Since Increment 3a made required
    skills a gate, an eligible offer can produce no gaps by definition, so this
    list has been coming back empty since then. A12 re-points the gap report at
    the offers a student is locked OUT of, which is where it belongs; that is
    Increment 6 and nothing here pre-empts it.
    """
    if not offer['skills']:
        return 1.0, []   # nothing asked for -> nothing to be short of

    total_score = 0.0
    max_score = 0.0
    gaps = []

    top_rank = max(PROF_RANK.values())

    for req in offer['skills']:
        skill_id = req['skill_id']
        min_needed = PROF_RANK[req['minimum_proficiency']]
        student_level = PROF_RANK.get(student['skills'].get(skill_id), 0)

        if req['importance'] == 'required':
            max_score += 1.0
            if student_level == 0:
                gaps.append({'skill_id': skill_id, 'gap_type': 'missing'})
            elif student_level < min_needed:
                gaps.append({'skill_id': skill_id, 'gap_type': 'insufficient'})
            else:
                # Headroom, normalised by how much headroom this skill allows.
                # When the offer asks for the top level there is none, and the
                # divisor would be zero - that skill simply contributes nothing.
                room = top_rank - min_needed
                if room > 0:
                    total_score += (student_level - min_needed) / room
        else:  # preferred
            max_score += 0.3
            if student_level == 0:
                pass            # not having a preferred skill is not a gap
            elif student_level >= min_needed:
                total_score += 0.3
            else:
                total_score += 0.1

    normalized = total_score / max_score if max_score > 0 else 1.0
    return normalized, gaps


# ============================================================
# STAGE 3 - Academic affinity (our formula)
# ============================================================

def academic_affinity_score(student: dict, exam_vectors, offer_vector) -> float:
    """
    A9. The student's grades, each one weighted by how related that exam is to
    THIS offer.

        affinity = sum(relatedness * grade) / sum(relatedness)

    It replaces `academic_fit`, which was `0.6 * cfu_margin + 0.4 * grade_qual`.
    Both halves of that read only the student: once A2 made min_cfu a single
    constant, cfu_margin was the same for every offer, and grade_qual always was.
    So the term added an identical number to every offer in a student's list -
    it could not change the order of anything, which is the one job a scoring
    term has.

    This version reads the offer. A student with 30 in Machine Learning and 24 in
    Computer Networks ranks differently on an ML offer than on a networking one,
    from the same two grades.

    `relatedness` is the cosine between the exam name and the offer text, clipped
    at 0 - the same clipping the semantic term already does, since cosine can
    come back slightly negative and a negative weight would invert that exam's
    grade.

    Both sets of vectors are encoded once by the caller and reused, so comparing
    every exam to every offer costs one dot product per pair instead of one model
    call per pair.

    Returns 0.0 when there is nothing to measure - no verified exams, or no
    readable grades. Same choice as D-11 made for distinctiveness when its
    denominator is zero: 0 is true, where a neutral 0.5 would assert something
    about coursework that does not exist.
    """
    exams = student.get('exams') or []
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


# ============================================================
# STAGE 4 - Preference match (our formula)
# ============================================================

def preference_match_score(preferences: Optional[dict], offer: dict) -> float:
    """
    A9 and D-12. The student's four stated preferences against this offer's real
    attributes.

    The term it replaces, `preference_alignment`, took only the offer as an
    argument - it could not see the student at all. It handed +0.4 to every paid
    offer and +0.2 to every remote one, for everybody, which made it a global
    "this offer is nice" score rather than a match.

    Four dimensions, and the renormalisation is the important part:

        Only dimensions the student actually answered are counted. Every enum
        defaults to 'any', and 'any' means "not answered" - not "scores zero".
        A student who skipped the form entirely gets 0.5 flat, so the 0.25 weight
        neither rewards nor punishes them.

    Without that rule the weight would quietly penalise every student who never
    opened the form, which at the moment is most of them.

    The city only counts when the student asked for on-site. It is meaningless
    for "remote only" and for "either", and D-12 settled that the form does not
    even ask for it in those cases.
    """
    if not preferences:
        return 0.5          # no profile saved yet - neutral, never zero

    answered = []

    # 1. Pay. 'required' is a hard want, 'preferred' a soft one.
    if preferences['pay'] != 'any':
        if offer['is_paid']:
            answered.append(1.0)
        else:
            answered.append(0.0 if preferences['pay'] == 'required' else 0.5)

    # 2. Where the work happens.
    if preferences['work_mode'] != 'any':
        if preferences['work_mode'] == 'remote':
            answered.append(1.0 if offer['is_remote'] else 0.0)
        else:                                   # on-site
            if offer['is_remote']:
                answered.append(0.0)
            else:
                city = (preferences['preferred_city'] or '').strip().lower()
                where = (offer['location'] or '').strip().lower()
                if not city:
                    answered.append(1.0)        # on-site, no city named
                elif city and where and (city in where or where in city):
                    answered.append(1.0)
                else:
                    answered.append(0.5)        # on-site, but not their city

    # 3. Company or research group. Matches internship_offers.type exactly.
    if preferences['setting'] != 'any':
        answered.append(1.0 if offer['type'] == preferences['setting'] else 0.0)

    # 4. Up to two domains, from the fixed list of six.
    wanted = [d for d in (preferences['domain_1'], preferences['domain_2']) if d]
    if wanted:
        answered.append(1.0 if offer['domain'] in wanted else 0.0)

    if not answered:
        return 0.5          # form saved, but every answer was "no preference"
    return sum(answered) / len(answered)


# ============================================================
# EXPLANATION STRINGS
# ============================================================

def make_explanation(final_score: float, semantic: float, skill_depth: float,
                     academic: float, preference: float,
                     matched: int, required_total: int,
                     gaps: list) -> str:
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

    # Overall verdict
    if final_score >= 0.62:
        parts.append("Strong overall match.")
    elif final_score >= 0.46:
        parts.append("Solid match.")
    elif final_score >= 0.32:
        parts.append("Moderate match.")
    else:
        parts.append("Weak match — consider strengthening your profile first.")

    # Skill detail
    if required_total > 0:
        parts.append(f"You meet {matched}/{required_total} required skills.")
    if gaps:
        missing = sum(1 for g in gaps if g['gap_type'] == 'missing')
        insuff = sum(1 for g in gaps if g['gap_type'] == 'insufficient')
        if missing > 0:
            parts.append(f"{missing} required skill(s) missing.")
        if insuff > 0:
            parts.append(f"{insuff} required skill(s) below the requested level.")

    # Semantic signal
    if semantic >= 0.65:
        parts.append("Your interests align well with this offer.")
    elif semantic <= 0.30:
        parts.append("Your description doesn't strongly overlap this offer's topic.")

    return " ".join(parts)


# ============================================================
# MAIN PIPELINE
# ============================================================

def run(student_id: int) -> dict:
    started = time.time()

    conn = mysql.connector.connect(**DB_CONFIG)
    cur = conn.cursor(dictionary=True)

    student = load_student(cur, student_id)
    if not student:
        cur.close(); conn.close()
        return {'error': f'Student {student_id} not found or not approved'}

    all_offers = load_open_offers(cur)

    # Stage 1: Eligibility
    eligible = []
    eligibility_records = []
    ineligible_gaps = []
    for o in all_offers:
        ok, reason = is_eligible(student, o)
        eligibility_records.append((student_id, o['id'], 1 if ok else 0, reason))
        if ok:
            eligible.append(o)
        else:
            # A12. The gap report, pointed the other way round.
            #
            # It used to be filled from the offers a student ALREADY qualifies
            # for, which under the eligibility gate means it was filled from
            # offers with nothing missing - so it has been empty since
            # Increment 3a. The offers worth reporting gaps for are the ones
            # the student is locked out of.
            for g in required_skill_gaps(student, o):
                ineligible_gaps.append((student_id, o['id'], g['skill_id'], g['gap_type']))

    # Persist eligibility (audit trail — the coordinator can inspect why an
    # offer was excluded for a given student).
    cur.execute("DELETE FROM eligibility WHERE student_id = %s", (student_id,))
    if eligibility_records:
        cur.executemany(
            "INSERT INTO eligibility (student_id, offer_id, is_eligible, reason) "
            "VALUES (%s, %s, %s, %s)",
            eligibility_records
        )

    # Clear old recommendation results for this student before writing fresh ones.
    cur.execute("DELETE FROM recommendation_scores WHERE student_id = %s", (student_id,))
    cur.execute("DELETE FROM similarity_scores WHERE student_id = %s", (student_id,))
    cur.execute("DELETE FROM competency_gaps WHERE student_id = %s", (student_id,))

    # A12. Written here, before the early return below, on purpose. A student
    # who qualifies for nothing at all returns out of this function two lines
    # down - and that student is exactly the one whose gap report matters most.
    # Writing this after the return would leave them the only person in the
    # system with no explanation of why.
    if ineligible_gaps:
        cur.executemany(
            "INSERT INTO competency_gaps (student_id, offer_id, skill_id, gap_type) "
            "VALUES (%s, %s, %s, %s)",
            ineligible_gaps
        )

    if not eligible:
        conn.commit(); cur.close(); conn.close()
        return {'student_id': student_id, 'recommendations_written': 0,
                'eligible_count': 0, 'total_offers': len(all_offers),
                'duration_ms': int((time.time() - started) * 1000)}

    # Stage 2: semantic similarity via MiniLM (Cat-2 pretrained model).
    #
    # This used to run after the formulas. It runs first now because
    # academic_affinity needs the offer embeddings too, and encoding them twice
    # would double the only slow part of the whole engine.
    anchor_text = student.get('competency_description') or \
        f"Student in {student['program']}"
    offer_texts = [
        (o['description'] or '') + ' ' + (o['domain'] or '') + ' ' + (o['title'] or '')
        for o in eligible
    ]
    semantic_scores = semantic_engine.similarity_matrix(anchor_text, offer_texts)

    # Encoded once, reused for every exam-to-offer comparison below.
    #
    # The alternative is a model call per (exam, offer) pair, which for five
    # exams and sixteen offers is eighty calls instead of two. Each comparison
    # is then a dot product over 384 normalised floats, which costs nothing.
    offer_vectors = semantic_engine.encode(offer_texts)
    exam_vectors = (
        semantic_engine.encode([e['exam_name'] for e in student['exams']])
        if student['exams'] else []
    )

    # Stage 3, 4, 5: our own formulas (no ML beyond the vectors above)
    skill_depth_scores = []
    academic_scores = []
    preference_scores = []
    per_offer_gaps = []
    per_offer_required_stats = []

    for i, o in enumerate(eligible):
        depth, gaps = skill_depth_score(student, o)
        skill_depth_scores.append(depth)
        academic_scores.append(
            academic_affinity_score(student, exam_vectors, offer_vectors[i])
        )
        preference_scores.append(
            preference_match_score(student.get('preferences'), o)
        )

        # For explanation strings
        required_total = sum(1 for s in o['skills'] if s['importance'] == 'required')
        matched = sum(
            1 for s in o['skills']
            if s['importance'] == 'required'
            and PROF_RANK.get(student['skills'].get(s['skill_id']), 0) >= PROF_RANK[s['minimum_proficiency']]
        )
        per_offer_required_stats.append((matched, required_total))
        per_offer_gaps.append(gaps)

    # Stage 6: weighted final score
    final_scores = []
    for i, o in enumerate(eligible):
        # Semantic returns [-1, 1] but is almost always in [0, 1] for real descriptions.
        # Clip to [0, 1] to keep the weighted sum interpretable.
        sem = max(0.0, min(1.0, semantic_scores[i]))
        final = (
            WEIGHT_SEMANTIC    * sem                   +
            WEIGHT_SKILL_DEPTH * skill_depth_scores[i] +
            WEIGHT_ACADEMIC    * academic_scores[i]    +
            WEIGHT_PREFERENCE  * preference_scores[i]
        )
        final_scores.append((o, sem, skill_depth_scores[i], academic_scores[i],
                             preference_scores[i], final, per_offer_gaps[i],
                             per_offer_required_stats[i]))

    # Sort by final score, descending
    final_scores.sort(key=lambda x: x[5], reverse=True)

    # Write to DB
    for rank, (o, sem, depth, acad, pref, final, gaps, req_stats) in enumerate(final_scores, start=1):
        matched, required_total = req_stats
        explanation = make_explanation(final, sem, depth, acad, pref, matched, required_total, gaps)

        # `coverage` was renamed to `skill_depth` by migration 025. Same column,
        # and now a name that matches what goes into it.
        cur.execute(
            "INSERT INTO similarity_scores (student_id, offer_id, cosine_similarity, skill_depth) "
            "VALUES (%s, %s, %s, %s)",
            (student_id, o['id'], round(sem, 5), round(depth, 4))
        )

        cur.execute(
            "INSERT INTO recommendation_scores (student_id, offer_id, score, explanation, rank_position) "
            "VALUES (%s, %s, %s, %s, %s)",
            (student_id, o['id'], round(final, 4), explanation, rank)
        )

        if gaps:
            cur.executemany(
                "INSERT INTO competency_gaps (student_id, offer_id, skill_id, gap_type) "
                "VALUES (%s, %s, %s, %s)",
                [(student_id, o['id'], g['skill_id'], g['gap_type']) for g in gaps]
            )

    conn.commit()
    cur.close()
    conn.close()

    return {
        'student_id': student_id,
        'recommendations_written': len(final_scores),
        'eligible_count': len(eligible),
        'total_offers': len(all_offers),
        'duration_ms': int((time.time() - started) * 1000),
    }


def run_all(student_ids: List[int]) -> dict:
    """
    Score several students inside ONE python process.

    Why this exists: starting python and loading MiniLM costs 15-20 seconds,
    while scoring one student costs milliseconds. semantic_engine keeps the
    model in a module-level variable, so the loop below loads it once instead
    of once per student.

    Each student is still scored by run() above. Nothing about the scoring
    changes — only how many times python has to start.
    """
    started = time.time()
    done = []
    failures = []

    for student_id in student_ids:
        try:
            result = run(student_id)
        except Exception as exc:
            result = {'error': str(exc)}

        if 'error' in result:
            # Reported, not hidden. One bad student does not stop the rest.
            failures.append('student %d: %s' % (student_id, result['error']))
        else:
            done.append(student_id)

    return {
        'students_processed': len(done),
        'students_failed': len(failures),
        'failures': failures,
        'duration_ms': int((time.time() - started) * 1000),
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    # One student. Used by profile.php, internships.php, admin/user-profile.php.
    parser.add_argument('--student-id', type=int)
    # Many students in one run. Used by includes/auto_ranking.php.
    parser.add_argument('--student-ids', type=str)
    args = parser.parse_args()

    if args.student_ids:
        ids = [int(part) for part in args.student_ids.split(',') if part.strip() != '']
        result = run_all(ids)
    elif args.student_id is not None:
        result = run(args.student_id)
    else:
        result = {'error': 'Give --student-id or --student-ids'}

    # JSON on stdout — PHP parses this
    print(json.dumps(result))