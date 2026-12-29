<?php
/**
 * ============================================================================
 * SWAP EXECUTOR — offering, answering and executing a rotation
 * ============================================================================
 * engines/swap_engine.py finds rotations and writes the plan. It never moves a
 * student. Everything that changes who holds which seat happens here, in PHP,
 * for two reasons:
 *
 *   - it has to be transactional against the rest of the application, and
 *   - it has to re-check the world inside that transaction, because planning
 *     happened earlier and the world may have moved since.
 *
 * ---------------------------------------------------------------------------
 * A ROTATION IS ALL OR NOTHING
 * ---------------------------------------------------------------------------
 * This is arithmetic, not policy. If Anna, Bruno and Carla are offered a
 * rotation and Bruno declines, Anna cannot move -- Bruno is still sitting in
 * the seat she was taking -- and Carla cannot move, because Anna never left
 * hers. One refusal does not remove one member. It ends the whole rotation.
 *
 * So: every member accepts, or nobody moves.
 *
 * ---------------------------------------------------------------------------
 * A DECLINE IS JUST A CHOICE
 * ---------------------------------------------------------------------------
 * Nothing is inferred from a refusal. A student who turns down a seat they
 * ranked higher has changed their mind, which is allowed. What is recorded is
 * narrow: that ONE pair of (student, seat) is never proposed again in this
 * cycle. They stay in the pool and may be offered a different seat tomorrow.
 *
 * That narrowness is also what makes the plan-offer-replan loop terminate.
 * Every run either executes a rotation or records a blocked pair, and both
 * shrink what is left to find.
 * ============================================================================
 */

require_once __DIR__ . '/Mailer.php';
// For recomputeOfferFilled(). db.php already loads this, but requiring it here
// too means the class does not silently depend on its caller's include order.
require_once __DIR__ . '/functions.php';

/** How long members get to answer, when the cycle has no swap deadline set. */
if (!defined('SWAP_RESPONSE_DAYS')) {
    define('SWAP_RESPONSE_DAYS', 7);
}

/**
 * The simulated answer rate, as a percentage, and its seed.
 *
 * Not every student in a demonstration logs in to answer, so the ones who have
 * not are given a simulated response -- the same affordance the cycle machine
 * already uses when the decision window closes, and stamped the same way, so a
 * real answer and a generated one are always distinguishable.
 *
 * The rate is higher than the 2-in-3 used for placement decisions, and it has
 * to be, because a rotation needs EVERY member to accept. At a two-thirds rate
 * a three-way rotation survives 29% of the time, so most runs would produce
 * nothing at all, which demonstrates nothing. At 80% it is 51%.
 *
 * The seed is fixed so the same offer always produces the same answers: a
 * demonstration that gives a different result each time cannot be rehearsed.
 * It is mixed with the loop id, so different rotations in one run still get
 * different answers.
 */
if (!defined('SWAP_SIM_ACCEPT_PERCENT')) {
    define('SWAP_SIM_ACCEPT_PERCENT', 80);
}
if (!defined('SWAP_SIM_SEED')) {
    define('SWAP_SIM_SEED', 20261228);
}

class SwapExecutor
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    // ---- QUERIES -----------------------------------------------------------

    /** Every planning run in this cycle, newest first. */
    public function rounds(int $cycleId): array
    {
        $stmt = $this->db->prepare("
            SELECT sr.*,
                   CONCAT(u.first_name, ' ', u.last_name) AS created_by_name,
                   (SELECT COUNT(*) FROM swap_loops l WHERE l.swap_round_id = sr.id) AS loop_count,
                   (SELECT COUNT(*) FROM swap_loops l
                     WHERE l.swap_round_id = sr.id AND l.status = 'executed') AS executed_count,
                   (SELECT COUNT(*) FROM swap_loops l
                     WHERE l.swap_round_id = sr.id AND l.status = 'cancelled') AS cancelled_count
            FROM swap_rounds sr
            LEFT JOIN users u ON u.id = sr.created_by
            WHERE sr.cycle_id = ?
            ORDER BY sr.id DESC
        ");
        $stmt->execute([$cycleId]);
        return $stmt->fetchAll();
    }

    /** The rotations of one planning run, each with its members attached. */
    public function loops(int $swapRoundId): array
    {
        $stmt = $this->db->prepare("
            SELECT * FROM swap_loops WHERE swap_round_id = ? ORDER BY students_helped DESC,
                                                                     positions_gained DESC, id ASC
        ");
        $stmt->execute([$swapRoundId]);
        $loops = $stmt->fetchAll();

        foreach ($loops as &$l) {
            $l['members'] = $this->members((int)$l['id']);
        }
        return $loops;
    }

    /** One rotation's members, in loop order, with the names on both sides. */
    public function members(int $loopId): array
    {
        $stmt = $this->db->prepare("
            SELECT m.*,
                   s.matricola,
                   CONCAT(su.first_name, ' ', su.last_name) AS student_name,
                   fo.title AS from_offer_title,
                   too.title AS to_offer_title,
                   COALESCE(fc.company_name, CONCAT(fp.first_name,' ',fp.last_name)) AS from_poster_name,
                   COALESCE(tc.company_name, CONCAT(tp.first_name,' ',tp.last_name)) AS to_poster_name
            FROM swap_loop_members m
            JOIN students s           ON s.id = m.student_id
            JOIN users su             ON su.id = s.user_id
            JOIN internship_offers fo ON fo.id = m.from_offer_id
            JOIN internship_offers too ON too.id = m.to_offer_id
            JOIN users fp             ON fp.id = fo.posted_by_user_id
            LEFT JOIN companies fc    ON fc.user_id = fp.id
            JOIN users tp             ON tp.id = too.posted_by_user_id
            LEFT JOIN companies tc    ON tc.user_id = tp.id
            WHERE m.swap_loop_id = ?
            ORDER BY m.position ASC
        ");
        $stmt->execute([$loopId]);
        return $stmt->fetchAll();
    }

    /** Which cycle a rotation belongs to, for the state guard. */
    public function cycleIdOfLoop(int $loopId): ?int
    {
        $stmt = $this->db->prepare("
            SELECT sr.cycle_id
            FROM swap_loops l
            JOIN swap_rounds sr ON sr.id = l.swap_round_id
            WHERE l.id = ?
        ");
        $stmt->execute([$loopId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /** Seats already refused in this cycle, for the screen. */
    public function blockedPairs(int $cycleId): array
    {
        $stmt = $this->db->prepare("
            SELECT b.*, CONCAT(u.first_name,' ',u.last_name) AS student_name,
                   s.matricola, o.title AS offer_title
            FROM swap_blocked_pairs b
            JOIN students s ON s.id = b.student_id
            JOIN users u    ON u.id = s.user_id
            JOIN internship_offers o ON o.id = b.offer_id
            WHERE b.cycle_id = ?
            ORDER BY b.id DESC
        ");
        $stmt->execute([$cycleId]);
        return $stmt->fetchAll();
    }

    /**
     * The swap offer waiting for one student, if there is one.
     *
     * Deliberately says how many OTHER students are involved rather than who
     * they are. A student does not need to know whose seat they are taking, and
     * the privacy chapter of the report would not survive telling them.
     */
    public function pendingForStudent(int $studentId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT m.id AS member_id, m.swap_loop_id, m.response,
                   m.student_rank_from, m.student_rank_to, m.positions_gained,
                   l.loop_size, l.respond_by, l.status AS loop_status,
                   fo.title AS from_offer_title,
                   too.title AS to_offer_title,
                   COALESCE(tc.company_name, CONCAT(tp.first_name,' ',tp.last_name)) AS to_poster_name,
                   c.name AS cycle_name, c.current_state
            FROM swap_loop_members m
            JOIN swap_loops l          ON l.id = m.swap_loop_id
            JOIN swap_rounds sr        ON sr.id = l.swap_round_id
            JOIN academic_cycles c     ON c.id = sr.cycle_id
            JOIN internship_offers fo  ON fo.id = m.from_offer_id
            JOIN internship_offers too ON too.id = m.to_offer_id
            JOIN users tp              ON tp.id = too.posted_by_user_id
            LEFT JOIN companies tc     ON tc.user_id = tp.id
            WHERE m.student_id = ?
              AND m.response = 'pending'
              AND l.status = 'offered'
              AND c.current_state = 'SWAP_WINDOW'
            ORDER BY l.id DESC
            LIMIT 1
        ");
        $stmt->execute([$studentId]);
        $row = $stmt->fetch();
        if (!$row) return null;

        $row['others'] = (int)$row['loop_size'] - 1;
        return $row;
    }

    /** What happened to this student's swap offers in this cycle, answered ones included. */
    public function historyForStudent(int $studentId, int $cycleId): array
    {
        $stmt = $this->db->prepare("
            SELECT m.response, m.response_source, m.responded_at,
                   m.student_rank_from, m.student_rank_to,
                   l.status AS loop_status, l.cancel_reason, l.loop_size,
                   fo.title AS from_offer_title, too.title AS to_offer_title
            FROM swap_loop_members m
            JOIN swap_loops l          ON l.id = m.swap_loop_id
            JOIN swap_rounds sr        ON sr.id = l.swap_round_id
            JOIN internship_offers fo  ON fo.id = m.from_offer_id
            JOIN internship_offers too ON too.id = m.to_offer_id
            WHERE m.student_id = ? AND sr.cycle_id = ?
              AND l.status IN ('offered','executed','cancelled')
            ORDER BY l.id DESC
        ");
        $stmt->execute([$studentId, $cycleId]);
        return $stmt->fetchAll();
    }

    // ---- THE COORDINATOR'S DECISIONS ---------------------------------------

    /**
     * Discard one rotation before it is ever shown to students.
     *
     * The tolerance limit is a number, and a number cannot know that a host has
     * complained or that a student has an arrangement nobody wrote down. This
     * is where that knowledge gets applied, and the reason is recorded because
     * a veto with no reason is indistinguishable from a mistake.
     *
     * Blocking the pairs as well is OFF by default: the coordinator is usually
     * objecting to one rotation, not to those students ever taking those seats.
     */
    public function discard(int $loopId, string $reason, bool $blockPairs = false): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'reason' => 'A reason is required to discard a rotation.'];
        }

        $loop = $this->loadLoop($loopId);
        if (!$loop)                       return ['ok' => false, 'reason' => 'That rotation was not found.'];
        if ($loop['status'] !== 'proposed') {
            return ['ok' => false, 'reason' => 'Only a rotation that has not been offered yet can be discarded.'];
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare("
                UPDATE swap_loops
                SET status = 'discarded', discard_reason = ?, decided_at = NOW()
                WHERE id = ?
            ")->execute([mb_substr($reason, 0, 255), $loopId]);

            if ($blockPairs) {
                $cycleId = (int)$loop['cycle_id'];
                foreach ($this->members($loopId) as $m) {
                    $this->blockPair($cycleId, (int)$m['student_id'], (int)$m['to_offer_id'],
                                     'coordinator_discarded');
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            return ['ok' => false, 'reason' => 'Could not discard it: ' . $e->getMessage()];
        }

        return ['ok' => true, 'reason' => null];
    }

    /**
     * Put the chosen rotations to their members.
     *
     * Each one moves to 'offered' and every member is notified and emailed.
     * Until a rotation is offered nothing has been promised to anybody, which
     * is why the coordinator can discard freely up to this point and not after.
     */
    public function offer(array $loopIds, string $respondBy, int $userId): array
    {
        $loopIds = array_values(array_unique(array_map('intval', $loopIds)));
        if (empty($loopIds)) {
            return ['ok' => false, 'reason' => 'Nothing was selected.', 'offered' => 0];
        }

        $ts = strtotime($respondBy);
        if ($ts === false || $ts < time()) {
            return ['ok' => false, 'reason' => 'The response deadline must be a date in the future.',
                    'offered' => 0];
        }
        $deadline = date('Y-m-d H:i:s', $ts);

        $offered = 0;
        $members = [];

        $this->db->beginTransaction();
        try {
            $mark = $this->db->prepare("
                UPDATE swap_loops
                SET status = 'offered', offered_at = NOW(), respond_by = ?
                WHERE id = ? AND status = 'proposed'
            ");
            foreach ($loopIds as $id) {
                $mark->execute([$deadline, $id]);
                if ($mark->rowCount() > 0) {
                    $offered++;
                    $members[$id] = $this->members($id);
                    $this->db->prepare("
                        UPDATE swap_rounds sr
                        JOIN swap_loops l ON l.swap_round_id = sr.id
                        SET sr.status = 'offered'
                        WHERE l.id = ?
                    ")->execute([$id]);
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            return ['ok' => false, 'reason' => 'Could not offer them: ' . $e->getMessage(), 'offered' => 0];
        }

        // Told after the commit, never inside it: a mail server that is slow or
        // down must not hold a database transaction open, and must not be able
        // to roll back a decision that has already been taken.
        foreach ($members as $loopId => $rows) {
            foreach ($rows as $m) {
                $this->tellMemberOffered($m, (int)$loopId, $deadline, count($rows) - 1);
            }
        }

        return ['ok' => true, 'reason' => null, 'offered' => $offered];
    }

    // ---- ANSWERS -----------------------------------------------------------

    /**
     * One student's own answer.
     *
     * The student id is checked against the member row rather than trusted from
     * the form, so a crafted post cannot answer on somebody else's behalf.
     */
    public function respond(int $loopId, int $studentId, string $choice): array
    {
        if (!in_array($choice, ['accepted', 'declined'], true)) {
            return ['ok' => false, 'reason' => 'That is not an answer.'];
        }

        $stmt = $this->db->prepare("
            SELECT m.id, m.response, l.status, l.respond_by, c.current_state
            FROM swap_loop_members m
            JOIN swap_loops l      ON l.id = m.swap_loop_id
            JOIN swap_rounds sr    ON sr.id = l.swap_round_id
            JOIN academic_cycles c ON c.id = sr.cycle_id
            WHERE m.swap_loop_id = ? AND m.student_id = ?
        ");
        $stmt->execute([$loopId, $studentId]);
        $row = $stmt->fetch();

        if (!$row)                                  return ['ok' => false, 'reason' => 'That swap offer is not yours.'];
        if ($row['current_state'] !== 'SWAP_WINDOW') return ['ok' => false, 'reason' => 'The swap window is closed.'];
        if ($row['status'] !== 'offered')            return ['ok' => false, 'reason' => 'That swap offer is no longer open.'];
        if ($row['response'] !== 'pending')          return ['ok' => false, 'reason' => 'You have already answered this.'];
        if ($row['respond_by'] && strtotime($row['respond_by']) < time()) {
            return ['ok' => false, 'reason' => 'The deadline for answering has passed.'];
        }

        $this->db->prepare("
            UPDATE swap_loop_members
            SET response = ?, response_source = 'student', responded_at = NOW()
            WHERE id = ?
        ")->execute([$choice, (int)$row['id']]);

        $settled = $this->settle($loopId);
        return ['ok' => true, 'reason' => null, 'outcome' => $settled['outcome']];
    }

    /**
     * Answer for everyone who has not answered, so the chain can be shown end to
     * end without every student logging in.
     *
     * Deliberate and disclosed, exactly like the simulated placement decisions
     * when the decision window closes. Every generated row is stamped
     * 'simulated' and the coordinator's screen shows which were which. Only
     * 'pending' rows are touched: a student who answered keeps their answer.
     */
    public function simulateOutstanding(int $swapRoundId): array
    {
        $stmt = $this->db->prepare("
            SELECT m.id, m.swap_loop_id
            FROM swap_loop_members m
            JOIN swap_loops l ON l.id = m.swap_loop_id
            WHERE l.swap_round_id = ? AND l.status = 'offered' AND m.response = 'pending'
            ORDER BY m.swap_loop_id ASC, m.position ASC
        ");
        $stmt->execute([$swapRoundId]);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return ['ok' => true, 'answered' => 0, 'accepted' => 0, 'declined' => 0, 'outcomes' => []];
        }

        $update = $this->db->prepare("
            UPDATE swap_loop_members
            SET response = ?, response_source = 'simulated', responded_at = NOW()
            WHERE id = ?
        ");

        $accepted = 0; $declined = 0; $loops = [];
        foreach ($rows as $r) {
            $loopId = (int)$r['swap_loop_id'];
            // Seeded per member, so the same offer always produces the same
            // answers and the demonstration can be rehearsed.
            mt_srand(SWAP_SIM_SEED + (int)$r['id']);
            $roll = mt_rand(1, 100);
            if ($roll <= SWAP_SIM_ACCEPT_PERCENT) {
                $update->execute(['accepted', (int)$r['id']]);
                $accepted++;
            } else {
                $update->execute(['declined', (int)$r['id']]);
                $declined++;
            }
            $loops[$loopId] = true;
        }

        $outcomes = [];
        foreach (array_keys($loops) as $loopId) {
            $outcomes[$loopId] = $this->settle($loopId)['outcome'];
        }

        return ['ok' => true, 'answered' => count($rows), 'accepted' => $accepted,
                'declined' => $declined, 'outcomes' => $outcomes];
    }

    /**
     * Decide what a rotation's answers add up to.
     *
     *   any decline  -> cancelled, and each decliner's refused seat remembered
     *   all accepted -> executed
     *   otherwise    -> nothing yet
     */
    public function settle(int $loopId): array
    {
        $loop = $this->loadLoop($loopId);
        if (!$loop || $loop['status'] !== 'offered') {
            return ['outcome' => 'none'];
        }

        $rows = $this->members($loopId);
        $declined = array_filter($rows, fn($m) => $m['response'] === 'declined');
        $pending  = array_filter($rows, fn($m) => $m['response'] === 'pending');

        if (!empty($declined)) {
            $cycleId = (int)$loop['cycle_id'];
            foreach ($declined as $m) {
                $this->blockPair($cycleId, (int)$m['student_id'], (int)$m['to_offer_id'],
                                 'student_declined');
            }
            $this->cancel($loopId, 'A member declined, so nobody moves.');
            return ['outcome' => 'cancelled'];
        }

        if (!empty($pending)) {
            return ['outcome' => 'waiting'];
        }

        $res = $this->execute($loopId);
        return ['outcome' => $res['ok'] ? 'executed' : 'failed', 'reason' => $res['reason'] ?? null];
    }

    /** Close a rotation that cannot happen, and tell its members. */
    public function cancel(int $loopId, string $reason): array
    {
        $loop = $this->loadLoop($loopId);
        if (!$loop) return ['ok' => false, 'reason' => 'That rotation was not found.'];
        if (!in_array($loop['status'], ['offered', 'proposed'], true)) {
            return ['ok' => false, 'reason' => 'That rotation is already settled.'];
        }

        $rows = $this->members($loopId);

        $this->db->prepare("
            UPDATE swap_loops
            SET status = 'cancelled', cancel_reason = ?, decided_at = NOW()
            WHERE id = ?
        ")->execute([mb_substr($reason, 0, 255), $loopId]);

        foreach ($rows as $m) {
            $this->tellMemberCancelled($m, $reason);
        }
        return ['ok' => true, 'reason' => null];
    }

    /**
     * Cancel every rotation of a run whose deadline has gone by with somebody
     * still silent. No answer is not a yes.
     */
    public function cancelExpired(int $swapRoundId): int
    {
        $stmt = $this->db->prepare("
            SELECT DISTINCT l.id
            FROM swap_loops l
            WHERE l.swap_round_id = ?
              AND l.status = 'offered'
              AND l.respond_by IS NOT NULL
              AND l.respond_by < NOW()
              AND EXISTS (SELECT 1 FROM swap_loop_members m
                          WHERE m.swap_loop_id = l.id AND m.response = 'pending')
        ");
        $stmt->execute([$swapRoundId]);

        $n = 0;
        foreach ($stmt->fetchAll() as $r) {
            $res = $this->cancel((int)$r['id'], 'The deadline passed with a member still to answer.');
            if ($res['ok']) $n++;
        }
        return $n;
    }

    // ---- EXECUTION ---------------------------------------------------------

    /**
     * Move everybody, or nobody.
     *
     * The re-check inside the transaction is the point of this method. Planning
     * ran earlier and the screen the coordinator is looking at could be minutes
     * or hours old: a student may have been moved by another rotation, a cycle
     * may have been closed, paperwork may have begun. Executing on stale data
     * would move a student out of a seat somebody else is already counting on.
     *
     * Seat counts do not change. A rotation moves students between seats that
     * are all already filled, so the number of accepted allocations per offer
     * is identical before and after -- which makes it a useful assertion rather
     * than a thing to hope for. Occupancy is recomputed anyway, because it is
     * derived from the allocations and the allocations have just changed.
     */
    public function execute(int $loopId): array
    {
        $this->db->beginTransaction();
        try {
            // Re-read inside the transaction. FOR UPDATE holds the rotation's
            // row so two coordinators pressing Execute at once cannot both pass
            // the checks below.
            $stmt = $this->db->prepare("
                SELECT l.id, l.status, sr.cycle_id, c.current_state
                FROM swap_loops l
                JOIN swap_rounds sr    ON sr.id = l.swap_round_id
                JOIN academic_cycles c ON c.id = sr.cycle_id
                WHERE l.id = ?
                FOR UPDATE
            ");
            $stmt->execute([$loopId]);
            $loop = $stmt->fetch();

            if (!$loop) {
                $this->db->rollBack();
                return ['ok' => false, 'reason' => 'That rotation was not found.'];
            }
            if ($loop['current_state'] !== 'SWAP_WINDOW') {
                $this->db->rollBack();
                return ['ok' => false, 'reason' => 'The swap window is no longer open.'];
            }
            if ($loop['status'] !== 'offered') {
                $this->db->rollBack();
                return ['ok' => false, 'reason' => 'That rotation is not open for execution.'];
            }

            $cycleId = (int)$loop['cycle_id'];

            $stmt = $this->db->prepare("
                SELECT m.*, a.id AS live_allocation, a.offer_id AS live_offer, a.decision,
                       (SELECT COUNT(*) FROM workflow_states w WHERE w.allocation_id = a.id) AS has_workflow
                FROM swap_loop_members m
                LEFT JOIN allocations a ON a.id = m.allocation_id
                WHERE m.swap_loop_id = ?
                ORDER BY m.position ASC
            ");
            $stmt->execute([$loopId]);
            $rows = $stmt->fetchAll();

            if (count($rows) < 2) {
                $this->db->rollBack();
                return ['ok' => false, 'reason' => 'That rotation has no members to move.'];
            }

            foreach ($rows as $m) {
                if ($m['live_allocation'] === null) {
                    return $this->abandon($loopId, 'A placement in the rotation no longer exists.');
                }
                if ($m['decision'] !== 'accepted') {
                    return $this->abandon($loopId, 'A placement in the rotation is no longer accepted.');
                }
                if ((int)$m['live_offer'] !== (int)$m['from_offer_id']) {
                    return $this->abandon($loopId, 'A placement has changed since this was planned.');
                }
                if ((int)$m['has_workflow'] > 0) {
                    return $this->abandon($loopId, 'Paperwork has already begun on a placement in the rotation.');
                }
                if ($m['response'] !== 'accepted') {
                    return $this->abandon($loopId, 'Not every member has accepted.');
                }
            }

            $move = $this->db->prepare("UPDATE allocations SET offer_id = ? WHERE id = ?");
            foreach ($rows as $m) {
                $move->execute([(int)$m['to_offer_id'], (int)$m['allocation_id']]);
            }

            // Derived, not adjusted -- the same rule the rest of the project
            // follows for seats. The total per offer should be unchanged.
            recomputeOfferFilled($this->db, $cycleId);

            $this->db->prepare("
                UPDATE swap_loops SET status = 'executed', decided_at = NOW() WHERE id = ?
            ")->execute([$loopId]);

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'reason' => 'The rotation could not be executed: ' . $e->getMessage()];
        }

        foreach ($this->members($loopId) as $m) {
            $this->tellMemberExecuted($m);
        }

        return ['ok' => true, 'reason' => null];
    }

    /**
     * A re-check failed: roll the moves back, then record the cancellation on
     * its own. The cancellation has to survive, so it is written outside the
     * transaction that was just abandoned.
     */
    private function abandon(int $loopId, string $why): array
    {
        $this->db->rollBack();
        $this->cancel($loopId, $why);
        return ['ok' => false, 'reason' => $why];
    }

    // ---- INTERNALS ---------------------------------------------------------

    private function loadLoop(int $loopId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT l.*, sr.cycle_id, sr.run_no
            FROM swap_loops l
            JOIN swap_rounds sr ON sr.id = l.swap_round_id
            WHERE l.id = ?
        ");
        $stmt->execute([$loopId]);
        return $stmt->fetch() ?: null;
    }

    /** Remember one refused seat. Writing the same pair twice is a no-op. */
    private function blockPair(int $cycleId, int $studentId, int $offerId, string $source): void
    {
        $this->db->prepare("
            INSERT INTO swap_blocked_pairs (cycle_id, student_id, offer_id, source)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE blocked_at = blocked_at
        ")->execute([$cycleId, $studentId, $offerId, $source]);
    }

    /** The user id behind a student id, for notifications and email. */
    private function userIdOf(int $studentId): ?int
    {
        $stmt = $this->db->prepare("SELECT user_id FROM students WHERE id = ?");
        $stmt->execute([$studentId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * In-app notification plus email, the pair this project sends together.
     *
     * notify() lives in auth.php, which every page loads. A guard costs nothing
     * and keeps a caller that has not loaded it from fataling here.
     */
    private function tell(int $studentId, string $title, string $message,
                          string $type, string $heading, string $bodyHtml,
                          string $subject, string $category): void
    {
        $userId = $this->userIdOf($studentId);
        if ($userId === null) return;

        if (function_exists('notify')) {
            notify($this->db, $userId, $title, $message, $type,
                   BASE_URL . '/student/my-placement.php');
        }

        Mailer::sendToUser($this->db, $userId, $subject,
                           Mailer::wrap($heading, $bodyHtml), $category);
    }

    private function tellMemberOffered(array $m, int $loopId, string $deadline, int $others): void
    {
        $by = date('j F Y', strtotime($deadline));
        $who = $others === 1 ? 'one other student is' : $others . ' other students are';

        $this->tell(
            (int)$m['student_id'],
            'A placement swap is open to you',
            'You can move from "' . $m['from_offer_title'] . '" to "' . $m['to_offer_title']
                . '", which you ranked higher. Answer by ' . $by . '.',
            'action',
            'A placement swap is open to you',
            '<p>You are holding <strong>' . htmlspecialchars($m['from_offer_title'], ENT_QUOTES)
                . '</strong>, which you put at number ' . (int)$m['student_rank_from']
                . ' on your preference list.</p>'
            . '<p>You can move to <strong>' . htmlspecialchars($m['to_offer_title'], ENT_QUOTES)
                . '</strong>, which you put at number ' . (int)$m['student_rank_to']
                . ' — ' . (int)$m['positions_gained'] . ' place(s) higher.</p>'
            . '<p>This swap is a rotation: ' . $who . ' involved, and <strong>everyone has to agree '
                . 'or nobody moves</strong>. If anyone declines, you keep the placement you have now.</p>'
            . '<p>Open <strong>My placement</strong> to accept or decline. Please answer by <strong>'
                . htmlspecialchars($by, ENT_QUOTES) . '</strong>.</p>',
            'A placement swap is open to you — please answer',
            'swap_offered'
        );
    }

    private function tellMemberExecuted(array $m): void
    {
        $this->tell(
            (int)$m['student_id'],
            'Your placement swap went through',
            'You have moved from "' . $m['from_offer_title'] . '" to "' . $m['to_offer_title'] . '".',
            'success',
            'Your placement swap went through',
            '<p>Everyone involved agreed, so the swap has been made.</p>'
            . '<p>You are now placed with <strong>' . htmlspecialchars($m['to_offer_title'], ENT_QUOTES)
                . '</strong>, hosted by ' . htmlspecialchars((string)$m['to_poster_name'], ENT_QUOTES)
                . '. That was number ' . (int)$m['student_rank_to'] . ' on your preference list.</p>'
            . '<p>Your previous placement, ' . htmlspecialchars($m['from_offer_title'], ENT_QUOTES)
                . ', has gone to another student.</p>',
            'Your placement swap went through',
            'swap_executed'
        );
    }

    private function tellMemberCancelled(array $m, string $reason): void
    {
        $this->tell(
            (int)$m['student_id'],
            'The placement swap did not go ahead',
            'You keep "' . $m['from_offer_title'] . '". ' . $reason,
            'info',
            'The placement swap did not go ahead',
            '<p>The swap you were offered has not been made, so <strong>nothing has changed</strong>.</p>'
            . '<p>You are still placed with <strong>'
                . htmlspecialchars($m['from_offer_title'], ENT_QUOTES) . '</strong>.</p>'
            . '<p>' . htmlspecialchars($reason, ENT_QUOTES) . '</p>'
            . '<p>A swap is all or nothing: the student taking a seat cannot move until the person '
                . 'in it leaves, so one refusal ends the whole rotation.</p>',
            'The placement swap did not go ahead',
            'swap_cancelled'
        );
    }
}
