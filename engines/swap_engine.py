"""
Swap Engine — post-publication rotation finder (Category-3 feature #4).

THE PROBLEM
-----------
The matcher produces a STABLE matching and stability_verifier.py proves it.
Stable means no single student and single offer can both do better by pairing
up. It does NOT mean nobody could be happier: a group of two or three students
can all be better off at once even when no two of them can, by rotating seats
between themselves.

Gale-Shapley cannot find those rotations, because a rotation is not something
any one student can reach alone. This engine finds them.

WHY EVERY ROTATION COSTS A HOST SOMETHING
-----------------------------------------
Worth knowing before reading the tolerance filter, because it is the reason the
filter exists instead of a cleaner rule:

  1. The matching is stable.
  2. Stable means: if a student prefers some offer to the one they got, that
     offer ranks the student BELOW every student it is currently holding -- if
     it did not, the two would form a blocking pair.
  3. An arrow only exists when the student prefers the target.

So the incoming student is ALWAYS ranked worse than the one leaving. "No host
ever receives someone it ranked lower" can never be satisfied, and a rule
saying so would find nothing, ever. Students gain and hosts pay; the only
question is how much, which is what tolerance_k answers.

THE ALGORITHM
-------------
  1. Load the pool: accepted allocations of one matching round.
  2. Build arrows. A -> B means the student holding A wants the offer B sits on.
  3. List every closed loop of 2 or 3 allocations.
  4. Drop any loop where some host would fall more than tolerance_k places.
  5. Score each survivor: students helped, and positions gained.
  6. Choose a set of loops sharing no student, maximising students helped and
     using positions gained only to break ties.
  7. Write the plan. Nothing is executed here.

Step 6 is the part that is not trivial. Taking the biggest loop first is wrong:
one loop of three can block two loops of two, helping three students where four
were possible. At this cohort size the search is exhaustive with branch and
bound, so the answer is provably the best. Past a measured size the number of
combinations grows too fast and it falls back to greedy plus a local
improvement pass, which is NOT guaranteed best and says so in its output.

WHAT THIS ENGINE NEVER DOES
---------------------------
It does not touch `allocations`. Moving students between seats has to be
transactional against the rest of the application, so it is done in PHP by
includes/SwapExecutor.php, which re-checks everything inside the transaction.
This engine only plans.

Usage:
    python swap_engine.py --cycle-id 1
    python swap_engine.py --cycle-id 1 --tolerance-k 5
    python swap_engine.py --cycle-id 1 --dry-run     (compute, write nothing)

OUTPUT (last stdout line is JSON, per the EngineRunner contract)
"""

import argparse
import json
import time
from itertools import combinations
from typing import Dict, List, Optional, Set, Tuple

import mysql.connector

from config import DB_CONFIG


# How many planning runs one cycle may have. Each run either executes a rotation
# or records a blocked pair, so the loop cannot run forever on its own -- this
# is the belt-and-braces limit the design asks for.
MAX_RUNS = 5

# Loops longer than three mean more people changing at once, and one refusal
# destroys the whole loop, so long loops almost never complete.
DEFAULT_MAX_LOOP_SIZE = 3

# The default company drop limit. Strict enough that no host is handed somebody
# far down its list, loose enough that rotations exist at all.
DEFAULT_TOLERANCE_K = 3

# Above this many candidate rotations the exhaustive search is abandoned before
# it starts. The crossover is a measured figure, not a guess -- see the
# measurements section of the report.
EXACT_MAX_CANDIDATES = 200

# A second guard on the same thing: even below the candidate limit, a pile of
# heavily overlapping loops can blow up. If the search passes this many nodes it
# gives up and the greedy path answers instead.
EXACT_MAX_NODES = 2_000_000

# student_skills allows 'expert'; offer_skills.minimum_proficiency stops at
# 'advanced'. Both are listed so an expert student is never read as unskilled.
PROF_RANK = {'beginner': 1, 'intermediate': 2, 'advanced': 3, 'expert': 4}


# ============================================================
# DATA LOADING
# ============================================================

def latest_round(cur, cycle_id: int) -> Optional[dict]:
    """
    The matching round the pool comes from.

    The newest round of this cycle, and only if it has allocations. Earlier
    rounds are settled: their students have had their turn and their seats are
    accounted for. A rotation inside an earlier round would move a student the
    rest of the cycle has already finished with.
    """
    cur.execute("""
        SELECT mr.id, mr.status,
               (SELECT COUNT(*) FROM allocations a WHERE a.round_id = mr.id) AS allocation_count
        FROM matching_rounds mr
        WHERE mr.cycle_id = %s
        ORDER BY mr.id DESC
        LIMIT 1
    """, (cycle_id,))
    return cur.fetchone()


def load_pool(cur, round_id: int) -> List[dict]:
    """
    Accepted allocations of one round that are still free to move.

    Three filters, each for its own reason:

      decision = 'accepted'   a rejected seat belongs to nobody and a pending
                              one is undecided, so neither can be traded. This
                              is why the swap window opens only after the
                              decision window has closed.

      no workflow_states row  the paperwork has not started. Today this can
                              never exclude anything, because workflows are
                              spawned at `finalise`, long after the swap window
                              -- but the moment that changes, a placement with a
                              signed agreement must stop being tradeable, and
                              the check is already here.
    """
    cur.execute("""
        SELECT a.id AS allocation_id, a.student_id, a.offer_id,
               s.matricola, s.program, s.total_cfu,
               CONCAT(su.first_name, ' ', su.last_name) AS student_name,
               o.title AS offer_title, o.min_cfu, o.required_program,
               COALESCE(co.company_name, CONCAT(pu.first_name, ' ', pu.last_name)) AS poster_name
        FROM allocations a
        JOIN students s          ON s.id = a.student_id
        JOIN users su            ON su.id = s.user_id
        JOIN internship_offers o ON o.id = a.offer_id
        JOIN users pu            ON pu.id = o.posted_by_user_id
        LEFT JOIN companies co   ON co.user_id = pu.id
        WHERE a.round_id = %s
          AND a.decision = 'accepted'
          AND a.id NOT IN (SELECT allocation_id FROM workflow_states)
        ORDER BY a.id ASC
    """, (round_id,))
    return cur.fetchall()


def load_preferences(cur, cycle_id: int) -> Dict[Tuple[int, int], int]:
    """(student_id, offer_id) -> the student's own rank of that offer. 1 = best."""
    cur.execute("""
        SELECT student_id, offer_id, `rank`
        FROM student_preferences
        WHERE cycle_id = %s
    """, (cycle_id,))
    return {(r['student_id'], r['offer_id']): int(r['rank']) for r in cur.fetchall()}


def load_offer_rankings(cur, cycle_id: int) -> Dict[Tuple[int, int], int]:
    """(offer_id, student_id) -> the poster's rank of that student. 1 = best."""
    cur.execute("""
        SELECT offer_id, student_id, `rank`
        FROM offer_rankings
        WHERE cycle_id = %s
    """, (cycle_id,))
    return {(r['offer_id'], r['student_id']): int(r['rank']) for r in cur.fetchall()}


def load_applications(cur, cycle_id: int) -> Set[Tuple[int, int]]:
    """Which (student, offer) pairs exist as a live application in this cycle."""
    cur.execute("""
        SELECT student_id, offer_id
        FROM applications
        WHERE cycle_id = %s AND status <> 'withdrawn'
    """, (cycle_id,))
    return {(r['student_id'], r['offer_id']) for r in cur.fetchall()}


def load_blocked(cur, cycle_id: int) -> Set[Tuple[int, int]]:
    """Seats a student has already refused, or the coordinator has barred."""
    cur.execute("""
        SELECT student_id, offer_id
        FROM swap_blocked_pairs
        WHERE cycle_id = %s
    """, (cycle_id,))
    return {(r['student_id'], r['offer_id']) for r in cur.fetchall()}


def load_skills(cur) -> Tuple[Dict[int, Dict[int, str]], Dict[int, List[dict]]]:
    """Student skills by student, and REQUIRED offer skills by offer."""
    cur.execute("SELECT student_id, skill_id, proficiency FROM student_skills")
    student_skills: Dict[int, Dict[int, str]] = {}
    for r in cur.fetchall():
        student_skills.setdefault(r['student_id'], {})[r['skill_id']] = r['proficiency']

    cur.execute("""
        SELECT offer_id, skill_id, minimum_proficiency
        FROM offer_skills
        WHERE importance = 'required'
    """)
    offer_required: Dict[int, List[dict]] = {}
    for r in cur.fetchall():
        offer_required.setdefault(r['offer_id'], []).append(r)

    return student_skills, offer_required


# ============================================================
# ELIGIBILITY, RE-CHECKED AT SWAP TIME
# ============================================================

def still_eligible(student: dict, offer: dict,
                   student_skills: Dict[int, Dict[int, str]],
                   offer_required: Dict[int, List[dict]]) -> Tuple[bool, Optional[str]]:
    """
    Is this student still eligible for this offer, today?

    Re-checked rather than read from the eligibility table, and that is a
    deliberate difference worth stating.

    The recommendation engine's eligibility test includes "filled >= capacity ->
    not eligible", and its answer is cached. Both are right for ITS job and
    wrong for this one. Every offer in the swap pool has somebody sitting in the
    seat being traded, so an occupancy test would rule out the entire pool. A
    rotation does not need a free seat: it needs a seat that is being vacated in
    the same breath.

    So what is checked here is the part of eligibility that is about the student
    and the offer and nothing else: programme, credits, and the skills the offer
    says it requires.

    GPA is deliberately not a gate. In this system the grade average is a
    SCORING signal inside the recommendation engine, never a pass/fail test, and
    inventing one here would reject students the matcher itself accepted.
    """
    if offer['min_cfu'] and int(student['total_cfu']) < int(offer['min_cfu']):
        return False, 'credits below the offer minimum'

    required_program = (offer['required_program'] or '').strip()
    if required_program and required_program.lower() != (student['program'] or '').lower():
        return False, 'programme does not match'

    held = student_skills.get(student['student_id'], {})
    for req in offer_required.get(offer['offer_id'], []):
        have = PROF_RANK.get(held.get(req['skill_id'], ''), 0)
        need = PROF_RANK.get(req['minimum_proficiency'], 0)
        if have < need:
            return False, 'a required skill is missing or below the level asked for'

    return True, None


# ============================================================
# STEP 2 — THE ARROWS
# ============================================================

def build_arrows(pool: List[dict],
                 prefs: Dict[Tuple[int, int], int],
                 offer_ranks: Dict[Tuple[int, int], int],
                 applications: Set[Tuple[int, int]],
                 blocked: Set[Tuple[int, int]],
                 student_skills: Dict[int, Dict[int, str]],
                 offer_required: Dict[int, List[dict]]
                 ) -> Tuple[Dict[int, List[int]], Dict[int, dict]]:
    """
    arrows[A] = the allocations whose seat the student on A would rather have.
    Returned with the pool indexed by allocation id, which every later step needs.

    Six conditions, all of which must hold. The tolerance limit is NOT one of
    them: it needs the whole rotation, because the drop depends on who is
    leaving the seat, which an arrow on its own does not know.
    """
    by_id = {a['allocation_id']: a for a in pool}
    arrows: Dict[int, List[int]] = {a['allocation_id']: [] for a in pool}

    for a in pool:
        aid = a['allocation_id']
        sid = a['student_id']
        rank_here = prefs.get((sid, a['offer_id']))

        # A student with no rank for the seat they are sitting in cannot be
        # said to prefer anything to it. That should not happen -- the matcher
        # only places students from their own preference list -- so it is
        # skipped rather than guessed at.
        if rank_here is None:
            continue

        for b in pool:
            bid = b['allocation_id']
            if bid == aid:
                continue
            if b['student_id'] == sid:
                continue
            # Two seats on the same offer are the same thing to the student.
            if b['offer_id'] == a['offer_id']:
                continue

            target = b['offer_id']

            # 1. Strictly prefers the target. Equal is not enough.
            rank_there = prefs.get((sid, target))
            if rank_there is None or rank_there >= rank_here:
                continue

            # 2. Applied to it. The preference list is built from applications,
            #    so this normally follows -- but a hand-made list may not.
            if (sid, target) not in applications:
                continue

            # 3. Still eligible for it, checked now rather than trusted.
            ok, _ = still_eligible(a, b, student_skills, offer_required)
            if not ok:
                continue

            # 4. The poster has them ranked. auto_ranking ranks every applicant,
            #    so this usually follows from (2) -- but a poster who ranked by
            #    hand may have left people off, and the matcher ignores an
            #    unranked applicant entirely.
            if (target, sid) not in offer_ranks:
                continue

            # 5. They have not already refused this seat in this cycle.
            if (sid, target) in blocked:
                continue

            arrows[aid].append(bid)

    for aid in arrows:
        arrows[aid].sort()
    return arrows, by_id


# ============================================================
# STEP 3 — THE ROTATIONS
# ============================================================

def find_loops(pool: List[dict], arrows: Dict[int, List[int]],
               max_loop_size: int) -> List[Tuple[int, ...]]:
    """
    Every closed loop of 2 or 3 allocations, each listed once.

    A loop is stored starting from its smallest allocation id so that A->B->C->A
    and B->C->A->B are recognised as the same rotation. Direction still matters:
    A->B->C->A and A->C->B->A move different students into different seats, and
    both are kept if both exist.
    """
    arrow_set = {(a, b) for a, bs in arrows.items() for b in bs}
    ids = [a['allocation_id'] for a in pool]
    seen: Set[Tuple[int, ...]] = set()
    loops: List[Tuple[int, ...]] = []

    def canonical(cycle: Tuple[int, ...]) -> Tuple[int, ...]:
        i = cycle.index(min(cycle))
        return cycle[i:] + cycle[:i]

    # Length 2: A wants B's seat and B wants A's.
    for a, b in combinations(ids, 2):
        if (a, b) in arrow_set and (b, a) in arrow_set:
            c = canonical((a, b))
            if c not in seen:
                seen.add(c)
                loops.append(c)

    # Length 3.
    if max_loop_size >= 3:
        for a in ids:
            for b in arrows[a]:
                for c in arrows[b]:
                    if c == a:
                        continue
                    if (c, a) not in arrow_set:
                        continue
                    key = canonical((a, b, c))
                    if key not in seen:
                        seen.add(key)
                        loops.append(key)

    return loops


# ============================================================
# STEPS 4 AND 5 — TOLERANCE AND SCORE
# ============================================================

def describe_loop(cycle: Tuple[int, ...], by_id: Dict[int, dict],
                  prefs: Dict[Tuple[int, int], int],
                  offer_ranks: Dict[Tuple[int, int], int],
                  tolerance_k: Optional[int]) -> Optional[dict]:
    """
    Turn one rotation into its full description, or None if the tolerance limit
    rejects it.

    Member i gives up its own seat and takes the seat of member i+1, so the
    poster being asked to accept a change is the poster of member i+1's offer.
    That poster loses member i+1 and gains member i.

    A rotation whose drop cannot be computed -- because the poster never ranked
    the student who is leaving -- is rejected rather than guessed at. The cost
    to the host is the one number this feature exists to control, so an unknown
    cost is not an acceptable answer.
    """
    n = len(cycle)
    members = []
    worst_drop = 0
    gained_total = 0

    for i, aid in enumerate(cycle):
        a = by_id[aid]
        nxt = by_id[cycle[(i + 1) % n]]

        sid = a['student_id']
        to_offer = nxt['offer_id']

        rank_from = prefs.get((sid, a['offer_id']))
        rank_to = prefs.get((sid, to_offer))
        if rank_from is None or rank_to is None:
            return None

        poster_in = offer_ranks.get((to_offer, sid))
        poster_out = offer_ranks.get((to_offer, nxt['student_id']))
        if poster_in is None or poster_out is None:
            return None

        drop = poster_in - poster_out
        worst_drop = max(worst_drop, drop)
        gained = rank_from - rank_to
        gained_total += gained

        members.append({
            'position': i + 1,
            'student_id': sid,
            'student_name': a['student_name'],
            'matricola': a['matricola'],
            'allocation_id': aid,
            'from_offer_id': a['offer_id'],
            'from_offer_title': a['offer_title'],
            'from_poster_name': a['poster_name'],
            'to_offer_id': to_offer,
            'to_offer_title': nxt['offer_title'],
            'to_poster_name': nxt['poster_name'],
            'student_rank_from': rank_from,
            'student_rank_to': rank_to,
            'positions_gained': gained,
            'poster_rank_out': poster_out,
            'poster_rank_in': poster_in,
            'poster_drop': drop,
        })

    if tolerance_k is not None and worst_drop > tolerance_k:
        return None

    return {
        'loop_size': n,
        'students_helped': n,
        'positions_gained': gained_total,
        'max_poster_drop': worst_drop,
        'members': members,
    }


# ============================================================
# STEP 6 — CHOOSING THE BEST SET
# ============================================================

def _masks(loops: List[dict]) -> Tuple[List[int], Dict[int, int]]:
    """Give every student in play a bit, and every loop a bitmask of its members."""
    index: Dict[int, int] = {}
    for lp in loops:
        for m in lp['members']:
            index.setdefault(m['student_id'], len(index))
    masks = []
    for lp in loops:
        mask = 0
        for m in lp['members']:
            mask |= 1 << index[m['student_id']]
        masks.append(mask)
    return masks, index


def choose_greedy(loops: List[dict], masks: List[int]) -> List[int]:
    """Take the best-scoring rotation that still fits, and repeat."""
    order = sorted(range(len(loops)),
                   key=lambda i: (loops[i]['students_helped'],
                                  loops[i]['positions_gained']),
                   reverse=True)
    used = 0
    chosen: List[int] = []
    for i in order:
        if masks[i] & used:
            continue
        used |= masks[i]
        chosen.append(i)
    return chosen


def improve_greedy(loops: List[dict], masks: List[int], chosen: List[int]) -> List[int]:
    """
    One local improvement pass over the greedy answer.

    The greedy rule's blind spot is exactly the trap in the design: one rotation
    of three can block two of two, helping three students where four were
    possible. So the pass tries dropping each chosen rotation and putting two
    others in its place.
    """
    def value(sel: List[int]) -> Tuple[int, int]:
        return (sum(loops[i]['students_helped'] for i in sel),
                sum(loops[i]['positions_gained'] for i in sel))

    best = list(chosen)
    best_value = value(best)
    improved = True

    while improved:
        improved = False
        for drop in list(best):
            rest = [i for i in best if i != drop]
            used = 0
            for i in rest:
                used |= masks[i]

            fits = [i for i in range(len(loops)) if i != drop and not (masks[i] & used)]
            for x, y in combinations(fits, 2):
                if masks[x] & masks[y]:
                    continue
                candidate = rest + [x, y]
                cv = value(candidate)
                if cv > best_value:
                    best, best_value = candidate, cv
                    improved = True
                    break
            if improved:
                break

    return best


def choose_exact(loops: List[dict], masks: List[int]) -> Tuple[Optional[List[int]], int]:
    """
    Branch and bound over every set of rotations that shares no student.

    Rotations are visited best-first, so a strong answer is found early and most
    branches die on the bound rather than being explored. The bound is the
    number of students still free that appear anywhere in the rotations not yet
    considered -- nothing beyond this point can help more students than that.

    Returns (chosen, nodes). chosen is None if the node budget ran out, in which
    case the caller falls back to greedy and says so in its output.
    """
    order = sorted(range(len(loops)),
                   key=lambda i: (loops[i]['students_helped'],
                                  loops[i]['positions_gained']),
                   reverse=True)
    ordered_masks = [masks[i] for i in order]
    helped = [loops[i]['students_helped'] for i in order]
    gained = [loops[i]['positions_gained'] for i in order]
    n = len(order)

    # suffix_mask[i] = every student appearing in rotations i..n-1
    suffix_mask = [0] * (n + 1)
    suffix_gain = [0] * (n + 1)
    for i in range(n - 1, -1, -1):
        suffix_mask[i] = suffix_mask[i + 1] | ordered_masks[i]
        suffix_gain[i] = suffix_gain[i + 1] + gained[i]

    best_sel: List[int] = []
    best_val = (0, 0)
    nodes = 0
    over_budget = False

    def walk(i: int, used: int, cur_helped: int, cur_gained: int, sel: List[int]) -> None:
        nonlocal best_sel, best_val, nodes, over_budget
        if over_budget:
            return
        nodes += 1
        if nodes > EXACT_MAX_NODES:
            over_budget = True
            return

        if (cur_helped, cur_gained) > best_val:
            best_val = (cur_helped, cur_gained)
            best_sel = list(sel)

        if i >= n:
            return

        # Could anything still reachable beat what we already have?
        reach_helped = cur_helped + bin(suffix_mask[i] & ~used).count('1')
        if reach_helped < best_val[0]:
            return
        if reach_helped == best_val[0] and cur_gained + suffix_gain[i] <= best_val[1]:
            return

        for j in range(i, n):
            if ordered_masks[j] & used:
                continue
            sel.append(j)
            walk(j + 1, used | ordered_masks[j],
                 cur_helped + helped[j], cur_gained + gained[j], sel)
            sel.pop()
            if over_budget:
                return

    walk(0, 0, 0, 0, [])

    if over_budget:
        return None, nodes
    return [order[j] for j in best_sel], nodes


# ============================================================
# PERSISTENCE
# ============================================================

def persist(cur, cycle_id: int, round_id: int, run_no: int,
            tolerance_k: Optional[int], max_loop_size: int, solver: str,
            candidates_found: int, candidates_allowed: int, pool_size: int,
            chosen: List[dict], runtime_ms: int, created_by: Optional[int]) -> int:
    helped = sum(c['students_helped'] for c in chosen)
    gained = sum(c['positions_gained'] for c in chosen)

    cur.execute("""
        INSERT INTO swap_rounds
            (cycle_id, matching_round, run_no, tolerance_k, max_loop_size, solver,
             candidates_found, candidates_allowed, pool_size,
             students_helped, positions_gained, runtime_ms, status, created_by)
        VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, 'planned', %s)
    """, (cycle_id, round_id, run_no,
          -1 if tolerance_k is None else tolerance_k,
          max_loop_size, solver,
          candidates_found, candidates_allowed, pool_size,
          helped, gained, runtime_ms, created_by))
    swap_round_id = cur.lastrowid

    for lp in chosen:
        cur.execute("""
            INSERT INTO swap_loops
                (swap_round_id, loop_size, students_helped, positions_gained,
                 max_poster_drop, status)
            VALUES (%s, %s, %s, %s, %s, 'proposed')
        """, (swap_round_id, lp['loop_size'], lp['students_helped'],
              lp['positions_gained'], lp['max_poster_drop']))
        loop_id = cur.lastrowid
        lp['swap_loop_id'] = loop_id

        for m in lp['members']:
            cur.execute("""
                INSERT INTO swap_loop_members
                    (swap_loop_id, position, student_id, allocation_id,
                     from_offer_id, to_offer_id,
                     student_rank_from, student_rank_to, positions_gained,
                     poster_rank_out, poster_rank_in, poster_drop)
                VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
            """, (loop_id, m['position'], m['student_id'], m['allocation_id'],
                  m['from_offer_id'], m['to_offer_id'],
                  m['student_rank_from'], m['student_rank_to'], m['positions_gained'],
                  m['poster_rank_out'], m['poster_rank_in'], m['poster_drop']))

    return swap_round_id


# ============================================================
# MAIN
# ============================================================

def run(cycle_id: int, tolerance_k: Optional[int], max_loop_size: int,
        dry_run: bool, created_by: Optional[int]) -> dict:
    started = time.time()

    conn = mysql.connector.connect(**DB_CONFIG)
    cur = conn.cursor(dictionary=True)

    cur.execute("SELECT id, name, current_state FROM academic_cycles WHERE id = %s", (cycle_id,))
    cycle = cur.fetchone()
    if not cycle:
        cur.close(); conn.close()
        return {'error': f'Cycle {cycle_id} not found'}

    if cycle['current_state'] != 'SWAP_WINDOW':
        cur.close(); conn.close()
        return {'error': 'The swap window is not open for this cycle (it is in '
                         + str(cycle['current_state']) + ').'}

    cur.execute("SELECT COALESCE(MAX(run_no), 0) AS n FROM swap_rounds WHERE cycle_id = %s",
                (cycle_id,))
    run_no = int(cur.fetchone()['n']) + 1
    if run_no > MAX_RUNS:
        cur.close(); conn.close()
        return {'error': f'This cycle has already had {MAX_RUNS} planning runs, which is the limit.'}

    rnd = latest_round(cur, cycle_id)
    if not rnd or int(rnd['allocation_count']) == 0:
        cur.close(); conn.close()
        return {'error': 'There is no matching round with placements to plan swaps for.'}
    round_id = int(rnd['id'])

    pool = load_pool(cur, round_id)
    if len(pool) < 2:
        cur.close(); conn.close()
        return {'error': 'Fewer than two placements are free to move, so no rotation is possible.'}

    prefs = load_preferences(cur, cycle_id)
    offer_ranks = load_offer_rankings(cur, cycle_id)
    applications = load_applications(cur, cycle_id)
    blocked = load_blocked(cur, cycle_id)
    student_skills, offer_required = load_skills(cur)

    arrows, by_id = build_arrows(pool, prefs, offer_ranks, applications, blocked,
                                 student_skills, offer_required)

    # Who is in the market at all, for the coordinator's screen. A student
    # holding their first choice has nothing they prefer, so they have no
    # outgoing arrow and can never be pulled into a rotation.
    satisfied = sum(1 for a in pool if prefs.get((a['student_id'], a['offer_id'])) == 1)
    want_to_move = sum(1 for a in pool if arrows[a['allocation_id']])

    raw_loops = find_loops(pool, arrows, max_loop_size)

    allowed: List[dict] = []
    for cyc in raw_loops:
        d = describe_loop(cyc, by_id, prefs, offer_ranks, tolerance_k)
        if d is not None:
            allowed.append(d)

    solver = 'greedy'
    nodes = 0
    chosen_idx: List[int] = []

    if allowed:
        masks, _ = _masks(allowed)
        if len(allowed) <= EXACT_MAX_CANDIDATES:
            exact, nodes = choose_exact(allowed, masks)
            if exact is not None:
                solver = 'exact'
                chosen_idx = exact
        if solver != 'exact':
            chosen_idx = improve_greedy(allowed, masks, choose_greedy(allowed, masks))

    chosen = [allowed[i] for i in chosen_idx]
    chosen.sort(key=lambda l: (-l['students_helped'], -l['positions_gained']))

    # Students who want to move and are in no chosen rotation: the chain from
    # their seat dead-ends, or the one rotation they were in lost the choice.
    # Reported rather than left out, because "wanting to move is not enough" is
    # a thing the coordinator should be able to see rather than be told.
    in_chosen = {m['student_id'] for l in chosen for m in l['members']}
    dead_ends = sum(1 for a in pool
                    if arrows[a['allocation_id']] and a['student_id'] not in in_chosen)

    runtime_ms = int((time.time() - started) * 1000)

    swap_round_id = None
    if not dry_run:
        swap_round_id = persist(cur, cycle_id, round_id, run_no, tolerance_k,
                                max_loop_size, solver, len(raw_loops), len(allowed),
                                len(pool), chosen, runtime_ms, created_by)
        conn.commit()

    cur.close()
    conn.close()

    return {
        'swap_round_id': swap_round_id,
        'cycle_id': cycle_id,
        'cycle_name': cycle['name'],
        'matching_round': round_id,
        'run_no': run_no,
        'runs_left': MAX_RUNS - run_no,
        'tolerance_k': tolerance_k,
        'max_loop_size': max_loop_size,
        'solver': solver,
        'search_nodes': nodes,
        'pool_size': len(pool),
        'students_satisfied': satisfied,
        'students_wanting_to_move': want_to_move,
        'students_dead_ended': dead_ends,
        'candidates_found': len(raw_loops),
        'candidates_allowed': len(allowed),
        'loops_chosen': len(chosen),
        'students_helped': sum(c['students_helped'] for c in chosen),
        'positions_gained': sum(c['positions_gained'] for c in chosen),
        'loops': chosen,
        'dry_run': bool(dry_run),
        'duration_ms': runtime_ms,
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument('--cycle-id', type=int, required=True)
    parser.add_argument('--tolerance-k', type=int, default=DEFAULT_TOLERANCE_K,
                        help='Most positions a host may drop. -1 means no limit.')
    parser.add_argument('--max-loop-size', type=int, default=DEFAULT_MAX_LOOP_SIZE)
    parser.add_argument('--created-by', type=int, default=None)
    parser.add_argument('--dry-run', action='store_true')
    args = parser.parse_args()

    k = None if args.tolerance_k is not None and args.tolerance_k < 0 else args.tolerance_k
    size = max(2, min(3, args.max_loop_size))

    print(json.dumps(run(args.cycle_id, k, size, args.dry_run, args.created_by)))
