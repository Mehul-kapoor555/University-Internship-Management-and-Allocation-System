"""
Supervisor Assignment Optimizer  (Category-3 feature #3)

PROBLEM
-------
After students accept their placements, every accepted placement needs exactly
one academic supervisor (a professor). We want an assignment that:
  - respects each professor's supervision_capacity (a HARD constraint),
  - only uses available professors (is_available = 1),
  - minimises a total COST that rewards domain fit and spreads load fairly.

This is a constrained assignment problem. We solve it with a classic two-phase
metaheuristic, the same shape described in the report:

  Phase 1 - GREEDY CONSTRUCTION
      Build a feasible assignment fast: walk the placements in a fixed order
      and give each one to the cheapest professor that still has spare capacity.

  Phase 2 - SWAP IMPROVEMENT (local search)
      Greedy is fast but rarely optimal. Repeatedly look for a pair of
      placements whose supervisors, if exchanged, lower the TOTAL cost without
      breaking capacity. Apply the single best improving swap, then look again.
      Stop when no swap improves the solution (a local optimum).

COST(professor p, placement a)
------------------------------
    cost = w_domain * domain_distance(p, a)
         + w_load   * load_penalty(p)

  domain_distance = 1 - cosine( embed(p.expertise_description),
                                embed(a.title + a.description + a.domain) )
        -> 0.0 when the professor's stated expertise matches the placement's
           subject perfectly, 1.0 when unrelated. Uses the same MiniLM encoder
           the matcher and recommender use (semantic_engine).

  load_penalty    = current_load / supervision_capacity  at the moment of the
        assignment. A professor who is already near capacity costs more, so the
        optimiser prefers to spread supervision rather than pile it on one person.

Lower total cost is better.

USAGE
-----
    python supervisor_optimizer.py --cycle-id 1
    python supervisor_optimizer.py --cycle-id 1 --dry-run    (compute, don't write)

OUTPUT (last stdout line is JSON, per the EngineRunner contract)
    {"assignments_written": 7, "total_cost": 2.9143, "greedy_cost": 3.1027,
     "swaps_applied": 2, "unassigned": 0, "duration_ms": 812}
"""

import argparse
import json
import time
from typing import Dict, List, Optional, Tuple

import mysql.connector

from config import DB_CONFIG
import semantic_engine


# Cost weights. Domain fit dominates; load balancing is a gentle tie-breaker.
W_DOMAIN = 0.8
W_LOAD = 0.2


# ============================================================
# DATA LOADING
# ============================================================

def load_placements(cur, cycle_id: int) -> List[dict]:
    """
    Accepted placements in this cycle that still need a supervisor.

    A placement is an allocation the student ACCEPTED. We skip any allocation
    that already has a supervisor_assignments row, so re-running the optimiser
    (e.g. after a second matching round) only assigns the new placements.

    posting_professor_id matters for research projects. A professor who posts
    one supervises the student on it day to day, which is a different job from
    being their academic tutor: the tutor is the university's independent check
    on how the placement is going. One person cannot be both their own work and
    the review of it, so the poster is kept out of the running for that student.
    For a company offer there is no professor on the supervising side and the
    column is NULL.
    """
    cur.execute("""
        SELECT a.id            AS allocation_id,
               a.student_id,
               o.id            AS offer_id,
               o.title,
               o.description,
               o.domain,
               CONCAT(u.first_name, ' ', u.last_name) AS student_name,
               -- NULL for a company offer; the professor's id for a research
               -- project they posted themselves.
               pp.id           AS posting_professor_id
        FROM allocations a
        JOIN matching_rounds r   ON r.id = a.round_id
        JOIN internship_offers o ON o.id = a.offer_id
        JOIN students s          ON s.id = a.student_id
        JOIN users u             ON u.id = s.user_id
        LEFT JOIN professors pp  ON pp.user_id = o.posted_by_user_id
        WHERE r.cycle_id = %s
          AND a.decision = 'accepted'
          AND a.id NOT IN (SELECT allocation_id FROM supervisor_assignments)
        ORDER BY a.id
    """, (cycle_id,))
    rows = cur.fetchall()
    for row in rows:
        parts = [row.get('title') or '', row.get('description') or '', row.get('domain') or '']
        row['text'] = '. '.join(p for p in parts if p).strip()
    return rows


def load_professors(cur, cycle_id: int) -> List[dict]:
    """
    Available professors with remaining capacity, for ONE cycle.

    remaining_capacity = supervision_capacity - load in this cycle. Professors
    whose load already meets or exceeds their capacity, or who are unavailable,
    are excluded entirely -- they cannot take any placement.

    The load is counted from supervisor_assignments for this cycle rather than
    read from professors.current_load. That column is a running total, so it was
    wrong in two ways: it carried load from previous cycles into a new one, and
    it could not describe an older cycle at all, which matters now that the
    coordinator can choose which finished cycle to assign supervisors for.
    """
    cur.execute("""
        SELECT p.id AS professor_id,
               p.expertise_description,
               p.supervision_capacity,
               (SELECT COUNT(*)
                  FROM supervisor_assignments sa
                  JOIN allocations a     ON a.id = sa.allocation_id
                  JOIN matching_rounds r ON r.id = a.round_id
                 WHERE sa.professor_id = p.id
                   AND r.cycle_id = %s) AS current_load,
               CONCAT(u.first_name, ' ', u.last_name) AS professor_name
        FROM professors p
        JOIN users u ON u.id = p.user_id
        WHERE p.is_available = 1
        ORDER BY p.id
    """, (cycle_id,))
    profs = []
    for row in cur.fetchall():
        remaining = int(row['supervision_capacity']) - int(row['current_load'])
        if remaining <= 0:
            continue
        row['remaining_capacity'] = remaining
        row['text'] = (row.get('expertise_description') or '').strip()
        profs.append(row)
    return profs


# ============================================================
# COST MATRIX
# ============================================================

def build_cost_matrix(placements: List[dict],
                      professors: List[dict]) -> Tuple[Dict[int, Dict[int, float]],
                                                       Dict[int, Dict[int, float]],
                                                       Dict[int, float]]:
    """
    cost[allocation_id][professor_id] = W_DOMAIN * domain_distance
                                      + W_LOAD   * load_penalty

    domain_distance is 1 - cosine similarity between the professor's expertise
    text and the placement's text, both embedded once with MiniLM. Everything is
    encoded in a single batch for speed.
    """
    # Encode every professor and placement text exactly once.
    prof_texts = [p['text'] for p in professors]
    place_texts = [a['text'] for a in placements]

    prof_vecs = semantic_engine.encode(prof_texts) if prof_texts else []
    place_vecs = semantic_engine.encode(place_texts) if place_texts else []

    # Load penalty depends only on the professor, not the placement.
    load_penalty = {}
    for p in professors:
        cap = int(p['supervision_capacity']) or 1
        load_penalty[p['professor_id']] = int(p['current_load']) / cap

    # domain_dist is kept alongside cost so the admin page can explain a pairing
    # instead of printing one opaque number. A cost of 0.42 can be a perfect
    # subject match on a nearly full professor or a mediocre one on a free
    # professor; those are opposite situations and the total cannot tell them
    # apart.
    cost = {}
    domain_dist = {}
    for ai, a in enumerate(placements):
        cost[a['allocation_id']] = {}
        domain_dist[a['allocation_id']] = {}
        supervising = a.get('posting_professor_id')
        for pi, p in enumerate(professors):
            # The professor supervising this placement cannot also be its
            # academic tutor. Dropping them from the options here is enough for
            # the whole run: greedy only picks from what is listed, and the swap
            # pass already refuses to move a placement to a professor missing
            # from its options.
            if supervising is not None and int(supervising) == int(p['professor_id']):
                continue
            # cosine sim -> both vectors are L2-normalised, so dot product.
            sim = float(place_vecs[ai].dot(prof_vecs[pi])) if len(place_texts) and len(prof_texts) else 0.0
            # Empty expertise or placement text -> neutral 0 similarity.
            domain_distance = 1.0 - max(-1.0, min(1.0, sim))
            domain_dist[a['allocation_id']][p['professor_id']] = domain_distance
            cost[a['allocation_id']][p['professor_id']] = (
                W_DOMAIN * domain_distance
                + W_LOAD * load_penalty[p['professor_id']]
            )
    return cost, domain_dist, load_penalty


# ============================================================
# PHASE 1 - GREEDY CONSTRUCTION
# ============================================================

def greedy_assign(placements: List[dict],
                  professors: List[dict],
                  domain_dist: Dict[int, Dict[int, float]]
                  ) -> Tuple[Dict[int, Optional[int]], Dict[int, int]]:
    """
    Walk placements in id order; give each to the feasible professor with the
    lowest cost RIGHT NOW. Decrement that professor's remaining capacity. If no
    professor has capacity left, the placement is left unassigned (None).

    The cost is worked out here rather than read from a fixed matrix, because
    the load half of it changes as professors fill up.

    Returns:
      assignment: allocation_id -> professor_id (or None if unassigned)
      remaining : professor_id  -> capacity left after greedy
    """
    remaining = {p['professor_id']: p['remaining_capacity'] for p in professors}
    capacity  = {p['professor_id']: (int(p['supervision_capacity']) or 1) for p in professors}
    start_load = {p['professor_id']: int(p['current_load']) for p in professors}
    taken = {p['professor_id']: 0 for p in professors}

    assignment: Dict[int, Optional[int]] = {}

    for a in placements:
        aid = a['allocation_id']
        best_pid, best_cost = None, float('inf')
        for pid, dist in domain_dist[aid].items():
            if remaining[pid] <= 0:
                continue
            # Price the professor AS THEY FILL UP. The load penalty used to be
            # worked out once before any assigning, from current_load, which is
            # zero for everyone at the start of a cycle -- so the whole load
            # term was zero for every pairing and the 0.2 weight did nothing.
            # Four professors ended up crammed to capacity while three got
            # nobody. Here the penalty counts the student about to be added, so
            # each one a professor takes makes the next one dearer.
            would_be_load = start_load[pid] + taken[pid] + 1
            c = W_DOMAIN * dist + W_LOAD * (would_be_load / capacity[pid])
            if c < best_cost:
                best_pid, best_cost = pid, c
        assignment[aid] = best_pid
        if best_pid is not None:
            remaining[best_pid] -= 1
            taken[best_pid] += 1

    return assignment, remaining


# ============================================================
# PHASE 2 - SWAP IMPROVEMENT (local search)
# ============================================================

def total_cost(assignment: Dict[int, Optional[int]],
               cost: Dict[int, Dict[int, float]]) -> float:
    return sum(cost[aid][pid] for aid, pid in assignment.items() if pid is not None)


def improve_by_swaps(assignment: Dict[int, Optional[int]],
                     cost: Dict[int, Dict[int, float]],
                     max_passes: int = 100) -> Tuple[Dict[int, Optional[int]], int, List[dict]]:
    """
    Repeatedly find the single best improving swap of two placements'
    supervisors and apply it. Swapping two ASSIGNED placements never changes
    anyone's load count (each professor still supervises the same number), so
    capacity stays valid automatically -- we only need to check that the swap
    lowers total cost.

    Stops at a local optimum (no swap improves) or after max_passes.

    Every swap is recorded so the admin page can show what phase two actually
    did. "5 swaps applied" says nothing; which two placements traded, and what
    it saved, is the part that shows the pass earning its keep.
    """
    swaps_applied = 0
    swap_log: List[dict] = []
    aids = [aid for aid, pid in assignment.items() if pid is not None]

    for _ in range(max_passes):
        best_delta = -1e-9   # require a real improvement (negative delta)
        best_pair = None

        for i in range(len(aids)):
            for j in range(i + 1, len(aids)):
                a1, a2 = aids[i], aids[j]
                p1, p2 = assignment[a1], assignment[a2]
                if p1 == p2:
                    continue
                # Both professors must be able to supervise the OTHER placement.
                if p2 not in cost[a1] or p1 not in cost[a2]:
                    continue
                current = cost[a1][p1] + cost[a2][p2]
                swapped = cost[a1][p2] + cost[a2][p1]
                delta = swapped - current      # negative => cheaper
                if delta < best_delta:
                    best_delta = delta
                    best_pair = (a1, a2)

        if best_pair is None:
            break   # local optimum reached

        a1, a2 = best_pair
        swap_log.append({
            'allocation_a': a1,
            'allocation_b': a2,
            'professor_a_before': assignment[a1],
            'professor_b_before': assignment[a2],
            'saved': round(-best_delta, 4),
        })
        assignment[a1], assignment[a2] = assignment[a2], assignment[a1]
        swaps_applied += 1

    return assignment, swaps_applied, swap_log


# ============================================================
# PERSISTENCE
# ============================================================

def persist(cur, assignment: Dict[int, Optional[int]],
            cost: Dict[int, Dict[int, float]]) -> int:
    """
    Write one supervisor_assignments row per assigned placement.
    allocation_id is UNIQUE, so we upsert defensively.
    """
    written = 0
    for aid, pid in assignment.items():
        if pid is None:
            continue
        c = round(cost[aid][pid], 4)
        cur.execute("""
            INSERT INTO supervisor_assignments (allocation_id, professor_id, cost_score)
            VALUES (%s, %s, %s)
            ON DUPLICATE KEY UPDATE professor_id = VALUES(professor_id),
                                    cost_score   = VALUES(cost_score)
        """, (aid, pid, c))
        written += 1

    # current_load is NOT incremented here. PHP recounts it from
    # supervisor_assignments for this cycle once the engine returns
    # (recomputeProfessorLoad), the same way offer seats are recounted rather
    # than adjusted. A counter that is incremented in one place and decremented
    # in another drifts the first time one of them is missed.

    return written


# ============================================================
# MAIN
# ============================================================

def cost_matrix_at_final_loads(domain_dist: Dict[int, Dict[int, float]],
                               professors: List[dict],
                               assignment: Dict[int, Optional[int]]
                               ) -> Tuple[Dict[int, Dict[int, float]], Dict[int, float]]:
    """
    Build the cost matrix at the loads the greedy pass actually produced.

    Greedy prices load as it goes, so there is no single fixed matrix while it
    runs. Once it has finished, every professor's final count is known and the
    numbers settle. Phase two can then use this matrix safely: swapping two
    placements leaves both professors supervising the same NUMBER of students,
    so the load half of the cost is identical before and after and cancels out
    of every comparison. Only subject fit can make a swap worth doing.
    """
    counts: Dict[int, int] = {}
    for pid in assignment.values():
        if pid is not None:
            counts[pid] = counts.get(pid, 0) + 1

    load_penalty: Dict[int, float] = {}
    for p in professors:
        pid = p['professor_id']
        cap = int(p['supervision_capacity']) or 1
        load_penalty[pid] = (int(p['current_load']) + counts.get(pid, 0)) / cap

    cost: Dict[int, Dict[int, float]] = {}
    for aid, per_prof in domain_dist.items():
        cost[aid] = {pid: W_DOMAIN * d + W_LOAD * load_penalty[pid]
                     for pid, d in per_prof.items()}
    return cost, load_penalty


def run(cycle_id: int, dry_run: bool = False) -> dict:
    started = time.time()
    conn = mysql.connector.connect(**DB_CONFIG)
    cur = conn.cursor(dictionary=True)

    cur.execute("SELECT id, name FROM academic_cycles WHERE id = %s", (cycle_id,))
    if not cur.fetchone():
        cur.close(); conn.close()
        return {'error': f'Cycle {cycle_id} not found'}

    placements = load_placements(cur, cycle_id)
    if not placements:
        cur.close(); conn.close()
        return {'error': 'No accepted placements awaiting a supervisor. '
                         'Students must accept their matches first.'}

    professors = load_professors(cur, cycle_id)
    if not professors:
        cur.close(); conn.close()
        return {'error': 'No available professors with spare supervision capacity.'}

    total_capacity = sum(p['remaining_capacity'] for p in professors)

    _unused, domain_dist, _unused2 = build_cost_matrix(placements, professors)

    # Phase 1 - prices each professor as they fill up
    assignment, _remaining = greedy_assign(placements, professors, domain_dist)
    greedy_assignment = dict(assignment)      # kept so the page can show what
                                              # greedy produced before swaps

    # Settle the numbers at the loads greedy produced, then everything after
    # this point works from one consistent matrix.
    cost, load_penalty = cost_matrix_at_final_loads(domain_dist, professors, assignment)
    greedy_cost = total_cost(assignment, cost)

    # Phase 2
    assignment, swaps, swap_log = improve_by_swaps(assignment, cost)
    final_cost = total_cost(assignment, cost)

    unassigned = sum(1 for pid in assignment.values() if pid is None)

    # ----- the detail the admin page needs -----------------------------------
    # Without this the page could only ever show totals, so a "preview" had no
    # names in it and there was nothing to review before committing.
    place_by_id = {a['allocation_id']: a for a in placements}
    prof_by_id = {p['professor_id']: p for p in professors}

    def _prof_name(pid):
        p = prof_by_id.get(pid)
        return p['professor_name'] if p else None

    proposed = []
    for aid, pid in assignment.items():
        a = place_by_id[aid]
        row = {
            'allocation_id': aid,
            'student_name': a.get('student_name'),
            'offer_title': a.get('title'),
            'domain': a.get('domain'),
            'professor_id': pid,
            'professor_name': _prof_name(pid),
            'moved_by_swap': greedy_assignment.get(aid) != pid,
        }
        if pid is not None:
            cap = int(prof_by_id[pid]['supervision_capacity']) or 1
            # Runner-up: the next cheapest professor who could have taken this
            # placement. Without it you cannot tell a near-tie from an obvious
            # choice, which is the first thing anyone asks about a pairing.
            others = sorted(
                ((c, opid) for opid, c in cost[aid].items() if opid != pid),
                key=lambda x: x[0]
            )
            runner = others[0] if others else None
            row.update({
                'cost': round(cost[aid][pid], 4),
                'domain_distance': round(domain_dist[aid][pid], 4),
                'load_penalty': round(load_penalty[pid], 4),
                'professor_capacity': cap,
                'professor_final_load': int(round(load_penalty[pid] * cap)),
            })
            if runner:
                rid = runner[1]
                rcap = int(prof_by_id[rid]['supervision_capacity']) or 1
                row.update({
                    'runner_up_name': _prof_name(rid),
                    'runner_up_distance': round(domain_dist[aid][rid], 4),
                    'runner_up_load': int(round(load_penalty[rid] * rcap)),
                    'runner_up_capacity': rcap,
                    # Gap in SUBJECT FIT, not in total cost.
                    #
                    # Comparing total cost made nonsense of this: a professor who
                    # ends up full carries the maximum load penalty, so an empty
                    # professor who is far worse on subject can still come out
                    # within a hair of them on cost. That flagged a 0.42-against-
                    # 0.70 gap as a close call. What the reader wants to know is
                    # whether the subject match was nearly tied.
                    'runner_up_fit_gap': round(domain_dist[aid][rid] - domain_dist[aid][pid], 4),
                })
        proposed.append(row)

    # Sort worst subject-fit first: if something looks wrong, it is at the top.
    proposed.sort(key=lambda r: (r['professor_id'] is not None,
                                 -(r.get('domain_distance') or 0)))

    swaps_detail = []
    for s in swap_log:
        a1, a2 = s['allocation_a'], s['allocation_b']
        swaps_detail.append({
            'student_a': place_by_id[a1].get('student_name'),
            'offer_a': place_by_id[a1].get('title'),
            'student_b': place_by_id[a2].get('student_name'),
            'offer_b': place_by_id[a2].get('title'),
            'professor_a_before': _prof_name(s['professor_a_before']),
            'professor_b_before': _prof_name(s['professor_b_before']),
            'professor_a_after': _prof_name(s['professor_b_before']),
            'professor_b_after': _prof_name(s['professor_a_before']),
            'saved': s['saved'],
        })

    written = 0
    if not dry_run:
        try:
            written = persist(cur, assignment, cost)
            conn.commit()
        except Exception as e:
            conn.rollback()
            cur.close(); conn.close()
            return {'error': f'Failed to persist assignments: {e}'}

    cur.close(); conn.close()

    return {
        'assignments_written': written,
        'placements': len(placements),
        'professors_available': len(professors),
        'total_capacity': total_capacity,
        'greedy_cost': round(greedy_cost, 4),
        'total_cost': round(final_cost, 4),
        'improvement': round(greedy_cost - final_cost, 4),
        'swaps_applied': swaps,
        'unassigned': unassigned,
        'dry_run': dry_run,
        'proposed': proposed,
        'swaps': swaps_detail,
        # The cost totals are comparable to each other but hard to read on their
        # own, because the load half inflates them whenever a professor fills up.
        # These two say what actually happened in plain terms.
        'avg_domain_distance': (
            round(sum(r['domain_distance'] for r in proposed if r['professor_id'] is not None)
                  / max(1, sum(1 for r in proposed if r['professor_id'] is not None)), 4)
        ),
        'professors_used': len({r['professor_id'] for r in proposed if r['professor_id'] is not None}),
        'duration_ms': int((time.time() - started) * 1000),
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument('--cycle-id', type=int, required=True)
    # Accept --dry-run as a valued flag ("1"/"true"/"yes") so it works both from
    # the CLI (python supervisor_optimizer.py --cycle-id 1 --dry-run 1) and from
    # PHP's EngineRunner, which only emits "--key value" pairs.
    parser.add_argument('--dry-run', nargs='?', const='1', default='0',
                        help='Pass 1 to compute without writing to the database.')
    args = parser.parse_args()
    dry = str(args.dry_run).lower() in ('1', 'true', 'yes')
    print(json.dumps(run(args.cycle_id, dry)))
