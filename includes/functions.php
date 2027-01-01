<?php
// Shared helper functions used across multiple pages.

/**
 * Returns the id of the single active academic cycle, or null if none.
 * Every cycle-scoped write (preferences, rankings) must stamp this so the
 * cycle FSM integrity checks — which filter WHERE cycle_id = ? — can see the data.
 */
function activeCycleId(PDO $db): ?int {
    $stmt = $db->query("SELECT id FROM academic_cycles WHERE is_active = 1 ORDER BY id DESC LIMIT 1");
    $id = $stmt->fetchColumn();
    return $id !== false ? (int)$id : null;
}

/**
 * Current state of the active cycle, or null when there is no active cycle.
 */
function cycleState(PDO $db): ?string {
    $stmt = $db->query(
        "SELECT current_state FROM academic_cycles WHERE is_active = 1 ORDER BY id DESC LIMIT 1"
    );
    $state = $stmt->fetchColumn();
    return $state !== false ? $state : null;
}

/**
 * May students see the offer list at all?
 *
 * Nothing is visible until the coordinator opens applications. Before that the
 * cycle is still being prepared — offers are being reviewed and corrected — so
 * showing them would advertise things that may still change or be rejected.
 *
 * From the moment applications open the list stays visible for the rest of the
 * cycle, so a student can always look back at what they applied to, even once
 * applying itself has closed.
 */
function studentsCanBrowse(PDO $db): bool {
    $state = cycleState($db);
    return $state !== null && $state !== 'DRAFT' && $state !== 'CANCELLED';
}

/**
 * May students still apply and change their preference order?
 *
 * Only while applications are open. Once the coordinator closes them the
 * student side becomes view-only: the matching runs on the applications and
 * preferences as they stood at that moment, so allowing either to change
 * afterwards would mean matching against data nobody agreed to.
 */
function studentsCanApply(PDO $db): bool {
    return cycleState($db) === 'APPLICATIONS_OPEN';
}

/**
 * May a poster still rank their applicants, or accept and reject them?
 *
 * Only while the ranking window is open. The student side has had
 * studentsCanApply() above since the beginning; the poster side had nothing at
 * all, and the consequences were not symmetrical:
 *
 *  - A poster could reorder their list AFTER the matching had run. The
 *    stability verifier reads `offer_rankings` live and keeps no snapshot of
 *    what the matcher used, so a list changed in between makes it judge a
 *    different market than the one the matching came from. It can report a
 *    blocking pair that never existed - and the cycle cannot advance until that
 *    check passes, so it could wedge with no explanation.
 *
 *  - A poster could reject an applicant after ranking closed, where it has no
 *    effect at all: applyOfferRankingDefaults() is what acts on a rejection and
 *    it runs once, on the close-ranking transition. The rejection looked like it
 *    worked and changed nothing.
 *
 * RANKING_OPEN, and not a wider window, because that is exactly the period the
 * coordinator has handed to the posters. `reopen_ranking` returns the cycle to
 * this state, so reopening gives them their turn back with no special case.
 */
function postersCanRank(PDO $db): bool {
    return cycleState($db) === 'RANKING_OPEN';
}

/**
 * May an offer be created or changed right now?
 *
 * Posting is allowed while the cycle is being set up (DRAFT) and while
 * applications are open. Not later: publishing an offer is what puts it into a
 * cycle, and the Go live button is itself confined to the application window,
 * so an offer posted after that has nowhere to go until the next cycle.
 *
 * Editing is narrower - DRAFT only - and has its own helper below.
 */
function offersCanBePosted(PDO $db): bool {
    return in_array(cycleState($db), ['DRAFT', 'APPLICATIONS_OPEN'], true);
}

/**
 * May an existing offer be edited right now?
 *
 * Only while the cycle is in DRAFT, which is before any student has seen an
 * offer, applied to it, or ranked it. Once applications open the offer is part
 * of a market people are acting on, and changing its required skills underneath
 * them would invalidate applications that were valid when they were made.
 *
 * An offer posted DURING the application window and then rejected therefore
 * cannot be fixed in that cycle; the poster submits a fresh one instead. That
 * is a deliberate consequence of keeping this rule simple.
 */
function offersCanBeEdited(PDO $db): bool {
    return cycleState($db) === 'DRAFT';
}

/**
 * Write one line into an offer's history.
 *
 * The history is append-only: nothing in the project updates or deletes a row
 * here. `internship_offers` holds only the CURRENT status and a single
 * rejection_reason that the next decision overwrites, so without this table
 * "why was this rejected last month" has no answer at all.
 *
 * The cycle is recorded as whatever is active at the time, and null is a
 * legitimate answer - an offer can be posted when no cycle is running.
 */
function logOfferEvent(PDO $db, int $offerId, string $event,
                       ?int $actorUserId = null, ?string $message = null): void {
    $stmt = $db->prepare(
        "INSERT INTO offer_history (offer_id, cycle_id, event, actor_user_id, message)
         VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([$offerId, activeCycleId($db), $event, $actorUserId, $message]);
}

/**
 * Recomputes internship_offers.filled from the allocations that actually exist.
 *
 *     filled = number of allocations on this offer with decision = 'accepted'
 *
 * `filled` used to be a running counter, incremented in two places and never
 * decremented anywhere. Publishing a round added one per matched student, and
 * the student accepting added one for the same seat again, so every seat was
 * counted twice. A rejection or a timeout left the count untouched, so the seat
 * was consumed permanently. Offers reported themselves full before anyone had
 * responded, and `check_unclaimed_offers_exist` — which gates the second
 * matching round on `capacity - filled > 0` — could never pass again.
 *
 * Deriving the number removes the whole class of problem: there is no counter
 * to drift, rejections and timeouts free their seat automatically because the
 * row stops being 'accepted', and running this twice changes nothing.
 *
 * Only a seat someone has ACCEPTED counts as taken. A pending allocation is an
 * offer awaiting an answer, not an occupied seat. This is safe because the
 * cycle FSM converts every remaining 'pending' to 'timed_out' when the decision
 * window closes, which happens before a second round can run — so no allocation
 * is still undecided at the point this number gates anything.
 *
 * @param int|null $offerId Recompute one offer, or every offer when null.
 */
function recomputeOfferFilled(PDO $db, int $cycleId, ?int $offerId = null): void {
    // Seats taken IN THIS CYCLE.
    //
    // This used to count every accepted allocation in the database, with no
    // cycle filter. Two cycles of eleven acceptances each gave twenty-two
    // against twenty seats, so offers were marked closed and the second cycle
    // could not see seats that were genuinely free. A seat is only occupied for
    // the cycle whose student took it; a new cycle starts with all of them free.
    $sql = "
        UPDATE internship_offers o
        SET o.filled = (
            SELECT COUNT(*)
            FROM allocations a
            JOIN matching_rounds r ON r.id = a.round_id
            WHERE a.offer_id = o.id
              AND a.decision = 'accepted'
              AND r.cycle_id = ?
        )
    ";
    if ($offerId !== null) {
        $stmt = $db->prepare($sql . " WHERE o.id = ?");
        $stmt->execute([$cycleId, $offerId]);
    } else {
        $stmt = $db->prepare($sql);
        $stmt->execute([$cycleId]);
    }

    // Keep the open/closed flag consistent with the number just written. Only
    // these two states are touched: an offer the coordinator archived, or one
    // still in draft, must not be dragged back open by a seat freeing up.
    $statusSql = "
        UPDATE internship_offers o
        SET o.status = CASE
            WHEN o.filled >= o.capacity THEN 'closed'
            ELSE 'open'
        END
        WHERE o.status IN ('open', 'closed')
    ";
    if ($offerId !== null) {
        $stmt = $db->prepare($statusSql . " AND o.id = ?");
        $stmt->execute([$offerId]);
    } else {
        $db->exec($statusSql);
    }
}

/**
 * Recount how many students each professor is supervising IN ONE CYCLE.
 *
 * Counted from supervisor_assignments rather than adjusted up and down, for the
 * same reason seats are: a stored counter that is incremented on one action and
 * decremented on another drifts the moment an action is missed. current_load
 * used to be a running total across every cycle ever, so a professor who took
 * three students in one cycle started the next one with three of their capacity
 * already gone, and after a few cycles nobody could be assigned at all.
 */
function recomputeProfessorLoad(PDO $db, int $cycleId): void {
    $stmt = $db->prepare("
        UPDATE professors p
        SET p.current_load = (
            SELECT COUNT(*)
            FROM supervisor_assignments sa
            JOIN allocations a     ON a.id = sa.allocation_id
            JOIN matching_rounds r ON r.id = a.round_id
            WHERE sa.professor_id = p.id
              AND r.cycle_id = ?
        )
    ");
    $stmt->execute([$cycleId]);
}

/**
 * Clear everything a new cycle should start without.
 *
 * A new cycle is an absolutely fresh start: every seat free, every student
 * available, every professor at zero load, every offer re-ranked against
 * whoever actually applies this time.
 *
 * Most of the system already behaves that way, because applications,
 * preferences, rankings, matching rounds, allocations, supervisor assignments
 * and workflow states are all keyed to a cycle and so simply do not exist in a
 * new one. The three things below are the exceptions: they live on rows that
 * are shared between cycles, so they have to be cleared by hand.
 *
 * What is deliberately NOT touched: the people, the offers themselves, skills,
 * academic records, the audit log, notifications, past cycles, and the NLP
 * score caches (eligibility, recommendation_scores, similarity_scores,
 * competency_gaps). Those describe how a student fits an offer, which does not
 * change because a new cycle started, and recomputing them costs real time.
 */
function resetDerivedStateForNewCycle(PDO $db): void {
    // Seats: all free again. An offer closed because an earlier cycle filled it
    // reopens; one the coordinator archived or left in draft is left alone.
    $db->exec("UPDATE internship_offers SET filled = 0 WHERE status IN ('open', 'closed')");
    $db->exec("UPDATE internship_offers SET status = 'open' WHERE status = 'closed'");

    // Supervision: every professor back to zero.
    $db->exec("UPDATE professors SET current_load = 0");

    // Applicant rankings are engine output and the table has no cycle of its
    // own, so last cycle's ranking would be reused for an offer whose
    // applicants have completely changed. Dropping them makes closing ranking
    // re-rank against this cycle's applicants.
    $db->exec("DELETE FROM applicant_rankings");
}