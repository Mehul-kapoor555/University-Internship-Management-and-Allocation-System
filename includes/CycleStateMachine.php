<?php
/**
 * ============================================================================
 * CYCLE STATE MACHINE — ENGINE (Layer 2)
 * ============================================================================
 * Generic FSM interpreter. Reads state from academic_cycles, transitions from
 * cycle_state_machine.php definition, evaluates guards via IntegrityChecker,
 * fires side effects, updates DB, writes audit row.
 *
 * Every ATTEMPT is audited, not only the ones that succeed. A refusal is part
 * of the cycle's history: it says somebody tried to move the cycle on and what
 * stopped them, which is exactly the question asked months later when an
 * allocation is queried. Previewing the checks records nothing — only a real
 * attempt does — so the log holds decisions rather than page loads.
 * ============================================================================
 */

require_once __DIR__ . '/integrity_checker.php';
// For recomputeOfferFilled(). db.php already loads this, but requiring it here
// too means the class does not silently depend on its caller's include order.
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/engine_runner.php';
require_once __DIR__ . '/Mailer.php';

class CycleStateMachine
{
    private PDO $db;
    private array $definition;
    private IntegrityChecker $checker;

    /**
     * What the automatic fill-in did on the transition that just ran. Set by
     * action_close_applications (student applications and preference lists) and
     * by action_close_ranking (offer rankings), so Cycle control can show the
     * work instead of it happening invisibly. Empty on any other transition.
     */
    private array $lastRankingSummary = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->definition = require __DIR__ . '/cycle_state_machine.php';
        $this->checker = new IntegrityChecker($db);
    }

    /** Summary of the last automatic application/ranking fill-in. */
    public function lastRankingSummary(): array
    {
        return $this->lastRankingSummary;
    }

    // ---- QUERIES ----

    public function loadCycle(?int $cycleId = null): ?array
    {
        if ($cycleId === null) {
            $stmt = $this->db->prepare("SELECT * FROM academic_cycles WHERE is_active = 1 LIMIT 1");
            $stmt->execute();
        } else {
            $stmt = $this->db->prepare("SELECT * FROM academic_cycles WHERE id = ?");
            $stmt->execute([$cycleId]);
        }
        $cycle = $stmt->fetch();
        return $cycle ?: null;
    }

    public function stateDef(string $stateName): ?array
    {
        return $this->definition[$stateName] ?? null;
    }

    public function availableTransitions(string $stateName): array
    {
        return $this->definition[$stateName]['transitions'] ?? [];
    }

    public function isVisibleTo(string $stateName, string $role): bool
    {
        $def = $this->stateDef($stateName);
        return $def && in_array($role, $def['visible_to'] ?? [], true);
    }

    public function transitionHistory(int $cycleId): array
    {
        $stmt = $this->db->prepare("
            SELECT t.*, CONCAT(u.first_name,' ',u.last_name) AS triggered_by_name
            FROM cycle_state_transitions t
            LEFT JOIN users u ON u.id = t.triggered_by_user_id
            WHERE t.cycle_id = ?
            ORDER BY t.transitioned_at ASC
        ");
        $stmt->execute([$cycleId]);
        return $stmt->fetchAll();
    }

    // ---- GUARDS ----

    public function evaluateTransitionGuards(array $cycle, string $transitionKey): array
    {
        $state = $this->definition[$cycle['current_state']] ?? null;
        if (!$state) return ['results' => [], 'all_passed' => false, 'error' => 'Unknown state'];

        $trans = $state['transitions'][$transitionKey] ?? null;
        if (!$trans) return ['results' => [], 'all_passed' => false, 'error' => 'Unknown transition'];

        $checkNames = $trans['requires'] ?? [];
        $results = $this->checker->runChecksForTransitions($checkNames, $cycle);

        $allPassed = true;
        foreach ($results as $r) {
            if ($r['status'] === 'fail') { $allPassed = false; break; }
        }
        return ['results' => $results, 'all_passed' => $allPassed, 'error' => null];
    }

    // ---- AUDIT ----

    /**
     * Name the checks that came back with one particular status.
     *
     * Goes into the audit note, so the log says WHICH check stopped the
     * transition rather than only that something did. runChecksForTransitions
     * keys its results by check name, which is the fallback when a check does
     * not supply a title.
     */
    private function summariseChecks(array $checks, string $status): string
    {
        $titles = [];
        foreach ($checks as $name => $c) {
            if (($c['status'] ?? '') === $status) {
                $titles[] = $c['title'] ?? $name;
            }
        }
        return $titles ? implode('; ', $titles) : '(none named)';
    }

    /**
     * Write the audit row for an attempt that was refused.
     *
     * Deliberately NOT inside a transaction: there is no state change to pair
     * it with, which is the whole point. The row records that an attempt was
     * made, by whom, and what stopped it.
     *
     * to_state is the state the attempt was aiming at. Where the transition is
     * not even defined from the current state there is no target, so the row
     * records no movement and the note says why.
     *
     * A failure here must not turn a refusal into a crash — the caller still
     * gets its answer — but it is logged rather than swallowed, because an
     * audit write that silently stops working is worse than one that is absent.
     */
    private function recordRefusal(int $cycleId, array $cycle, string $currentState,
                                   ?string $targetState, string $transitionKey,
                                   int $triggeredByUserId, string $notes): void
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO cycle_state_transitions
                    (cycle_id, from_state, to_state, round_number, transition_key,
                     triggered_by_user_id, guard_result, notes)
                VALUES (?, ?, ?, ?, ?, ?, 'failed', ?)
            ");
            $stmt->execute([
                $cycleId,
                $currentState,
                $targetState ?? $currentState,
                (int)($cycle['current_round'] ?? 1),
                $transitionKey,
                $triggeredByUserId,
                $notes,
            ]);
        } catch (Throwable $e) {
            error_log(sprintf(
                'cycle refusal audit failed for cycle %d, transition %s: %s',
                $cycleId, $transitionKey, $e->getMessage()
            ));
        }
    }

    // ---- MAIN OPERATION ----

    public function attemptTransition(int $cycleId, string $transitionKey,
                                      int $triggeredByUserId,
                                      bool $overrideWarnings = false,
                                      ?string $notes = null): array
    {
        $cycle = $this->loadCycle($cycleId);
        if (!$cycle) return ['ok' => false, 'reason' => 'Cycle not found', 'checks' => [], 'new_state' => null];

        $currentState = $cycle['current_state'];
        $stateDef = $this->definition[$currentState] ?? null;
        if (!$stateDef) return ['ok' => false, 'reason' => "Unknown current state: $currentState", 'checks' => [], 'new_state' => null];

        $trans = $stateDef['transitions'][$transitionKey] ?? null;
        if (!$trans) {
            // Only reachable from a stale page or a crafted request, but it is
            // still an attempt and the log should show it was turned away.
            $this->recordRefusal(
                $cycleId, $cycle, $currentState, null, $transitionKey, $triggeredByUserId,
                "Not available from '$currentState'."
            );
            return ['ok' => false, 'reason' => "Transition '$transitionKey' not allowed from '$currentState'", 'checks' => [], 'new_state' => null];
        }

        $eval = $this->evaluateTransitionGuards($cycle, $transitionKey);
        $checks = $eval['results'];

        $hasHardFail = false;
        foreach ($checks as $c) if ($c['status'] === 'fail') $hasHardFail = true;
        if ($hasHardFail) {
            $this->recordRefusal(
                $cycleId, $cycle, $currentState, $trans['target'], $transitionKey, $triggeredByUserId,
                'Blocked by failed checks: ' . $this->summariseChecks($checks, 'fail')
            );
            return ['ok' => false, 'reason' => 'One or more integrity checks failed.',
                    'checks' => $checks, 'new_state' => null];
        }

        $hasWarn = false;
        foreach ($checks as $c) if ($c['status'] === 'warn') $hasWarn = true;
        if ($hasWarn && !$overrideWarnings) {
            $this->recordRefusal(
                $cycleId, $cycle, $currentState, $trans['target'], $transitionKey, $triggeredByUserId,
                'Warnings not overridden: ' . $this->summariseChecks($checks, 'warn')
            );
            return ['ok' => false, 'reason' => 'Warnings present — confirm override to proceed.',
                    'checks' => $checks, 'new_state' => null];
        }

        $this->db->beginTransaction();
        try {
            $targetState = $trans['target'];
            $incrementsRound = !empty($trans['increments_round']);
            $newRound = (int)$cycle['current_round'] + ($incrementsRound ? 1 : 0);

            $stmt = $this->db->prepare("
                UPDATE academic_cycles SET current_state = ?, current_round = ? WHERE id = ?
            ");
            $stmt->execute([$targetState, $newRound, $cycleId]);

            $guardResult = $hasWarn ? 'overridden' : 'passed';
            $stmt = $this->db->prepare("
                INSERT INTO cycle_state_transitions
                    (cycle_id, from_state, to_state, round_number, transition_key,
                     triggered_by_user_id, guard_result, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$cycleId, $currentState, $targetState, $newRound,
                            $transitionKey, $triggeredByUserId, $guardResult, $notes]);

            if (!empty($trans['on_transition'])) {
                $actionName = $trans['on_transition'];
                $freshCycle = $this->loadCycle($cycleId);
                $this->runAction($actionName, $freshCycle);
            }

            // A cycle that has reached a terminal state is no longer the cycle
            // the system is running, so stand it down.
            //
            // is_active and current_state answer different questions - "is this
            // the cycle in charge" and "how far has it got". Only cancelling
            // used to answer the first one, so a cycle that finished normally
            // kept is_active = 1 for ever: Cycle control said it was closed
            // while the cycles list still showed it as Running now, and
            // loadCycle() could still hand it back as the cycle in charge.
            //
            // Both terminal states are handled here rather than in one
            // transition's action, so any future terminal state is covered too.
            if (!empty($this->definition[$targetState]['is_terminal'])) {
                $stmt = $this->db->prepare("UPDATE academic_cycles SET is_active = 0 WHERE id = ?");
                $stmt->execute([$cycleId]);
            }

            $this->db->commit();
            return ['ok' => true, 'reason' => 'Transitioned.',
                    'checks' => $checks, 'new_state' => $targetState];

        } catch (Exception $e) {
            $this->db->rollBack();
            return ['ok' => false, 'reason' => 'Transition failed: ' . $e->getMessage(),
                    'checks' => $checks, 'new_state' => null];
        }
    }

    // ---- SIDE EFFECTS ----

    private function runAction(string $actionName, array $cycle): void
    {
        if (!method_exists($this, $actionName)) return;
        $this->$actionName($cycle);
    }

    private function action_notify_all_applications_open(array $cycle): void
    {
        // A5. The cycle takes ownership of its offer set at this exact moment.
        //
        // Deliberately before the notification. The whole transition runs inside
        // one transaction, so if admission fails nothing is sent and the cycle
        // does not open at all. A cycle that has told every student it is open
        // but owns no offer set would be worse than one that refused to open.
        //
        // The method keeps its old name, and the string naming it in
        // cycle_state_machine.php is untouched. runAction() resolves that string
        // with method_exists() and returns silently when it does not match, so a
        // rename that missed one of the two places would stop the notification
        // AND the admission with no error anywhere. Not worth the tidier name.
        $this->admitOpenOffersToCycle($cycle);

        $this->notifyAllOfRole('student',
            'Applications are open',
            'The internship cycle "' . $cycle['name'] . '" is now open. Browse offers and apply.',
            'info', '/internships.php');
    }

    /**
     * Writes one `cycle_offers` row for every offer that is open right now.
     *
     * One row means "this offer belongs to this cycle". Offers are reused from
     * cycle to cycle - starting a cycle reopens every closed offer - so without
     * this table there is no way afterwards to say which offers a finished cycle
     * actually ran with.
     *
     * INSERT IGNORE, not INSERT: the unique key on (cycle_id, offer_id) makes a
     * repeat harmless, so admitting twice cannot fail the transition. Nothing fires
     * this twice today - `reopen_applications` carries no on_transition - but a
     * guard that costs one word is cheaper than one that has to be remembered.
     *
     * `added_at` is left out on purpose: DEFAULT CURRENT_TIMESTAMP fills it, and
     * that timestamp is what separates the offers the cycle opened with from the
     * ones admitted later by go-live.
     */
    private function admitOpenOffersToCycle(array $cycle): void
    {
        $stmt = $this->db->prepare("
            INSERT IGNORE INTO cycle_offers (cycle_id, offer_id)
            SELECT ?, o.id
              FROM internship_offers o
             WHERE o.status = 'open'
        ");
        $stmt->execute([(int)$cycle['id']]);
    }

    private function action_close_applications(array $cycle): void
    {
        // Phase one of the automatic fill-in. Students who applied to nothing
        // get applications generated for them, and everyone with applications
        // gets a ranked preference list.
        //
        // This has to happen HERE and not at matching time. Professors and
        // companies rank the students who applied to their offer, so every
        // application must exist before the ranking window opens. When this ran
        // just before matching, generated applications appeared after ranking
        // had already closed: the posters never saw those students, and an
        // offer ranked by hand was then skipped by the fill-in, so those
        // students reached the matcher with no opinion against them and were
        // dropped for nothing.
        require_once __DIR__ . '/auto_ranking.php';
        $this->lastRankingSummary = applyStudentDefaults($this->db, (int)$cycle['id']);

        $this->notifyAllOfRole('coordinator',
            'Applications closed',
            'The application window for "' . $cycle['name'] . '" has closed. '
                . 'Preference lists are ready. ' . describeStudentDefaults($this->lastRankingSummary),
            'info', '/admin/cycle-control.php');
    }

    private function action_notify_posters_to_rank(array $cycle): void
    {
        $this->notifyAllOfRole('company',
            'Rank your applicants',
            'Ranking is now open for cycle "' . $cycle['name'] . '". Please rank your applicants.',
            // Ranking moved onto the applicants page; the separate
            // rank-applicants.php no longer exists.
            'action', '/company/applicants.php');
        $this->notifyAllOfRole('professor',
            'Rank your applicants',
            'Ranking is now open for cycle "' . $cycle['name'] . '". Please rank your applicants.',
            'action', '/professor/applicants.php');
    }

    private function action_close_ranking(array $cycle): void
    {
        // Phase two of the automatic fill-in. Any offer whose poster did not
        // rank gets a full ranking of all its applicants from the NLP scores.
        // Runs after the posters have had their turn, so a hand-made ranking is
        // never overwritten, and every offer still reaches the matcher with an
        // opinion on everyone who applied to it.
        require_once __DIR__ . '/auto_ranking.php';
        $this->lastRankingSummary = applyOfferRankingDefaults($this->db, (int)$cycle['id']);

        $this->notifyAllOfRole('coordinator',
            'Ranking closed',
            'The ranking window for "' . $cycle['name'] . '" has closed. '
                . 'Offer rankings are ready. ' . describeOfferRankingDefaults($this->lastRankingSummary),
            'info', '/admin/cycle-control.php');
    }

    // action_run_matching_engine used to live here.
    //
    // It ran the matcher and the stability verifier as part of the run_matching
    // transition, which meant both ran inside this class's transaction while it
    // held a write lock on the cycle's row. matching_rounds has a foreign key to
    // that row, so the matcher's INSERT could never complete: it waited on a
    // lock that would only be released once the matcher finished. It also threw
    // the engine's error away, so the failure was invisible.
    //
    // Both engines are now started by the coordinator from buttons on
    // admin/cycle-control.php while the cycle sits in MATCHING_RUNNING. Nothing
    // is in a transaction then, the lock does not exist, and the engine's own
    // output is shown on the page.
    //
    // Everything the matcher reads already exists by this point: preference
    // lists were built when applications closed and offer rankings when ranking
    // closed. If the matcher reports students it could not see, the thing to
    // check is whether those two actions fired - matching_engine.py returns
    // applied_but_unranked for exactly that reason.

    private function action_publish_results_to_students(array $cycle): void
    {
        $stmt = $this->db->prepare("
            SELECT id FROM matching_rounds WHERE cycle_id = ? ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([(int)$cycle['id']]);
        $round = $stmt->fetch();
        if (!$round) return;

        $stmt = $this->db->prepare("
            UPDATE allocations SET status = 'confirmed', round_number = ?
            WHERE round_id = ?
        ");
        $stmt->execute([(int)$cycle['current_round'], (int)$round['id']]);

        $stmt = $this->db->prepare("
            UPDATE matching_rounds SET status = 'published' WHERE id = ?
        ");
        $stmt->execute([(int)$round['id']]);

        $stmt = $this->db->prepare("
            SELECT s.user_id, o.title
            FROM allocations a
            JOIN students s ON s.id = a.student_id
            JOIN internship_offers o ON o.id = a.offer_id
            WHERE a.round_id = ?
        ");
        $stmt->execute([(int)$round['id']]);
        foreach ($stmt->fetchAll() as $row) {
            $this->notify((int)$row['user_id'],
                'You have been matched — accept or reject',
                'You have been matched with "' . $row['title'] . '". Please respond before the decision deadline.',
                'action', '/applications.php');

            // Also send the message through the Mailer adapter, which records
            // every attempt in sent_emails and shows it on the email log.
            $body = Mailer::wrap('You have been matched',
                '<p>Good news — you have been matched with '
                . '<strong>' . htmlspecialchars($row['title'], ENT_QUOTES) . '</strong>.</p>'
                . '<p>Please log in and either accept or reject your placement so the '
                . 'coordinator can finalise the cycle.</p>');
            Mailer::sendToUser($this->db, (int)$row['user_id'],
                'You have been matched — please respond', $body, 'match_published');
        }
    }

    /**
     * Cancelling a cycle also stands it down.
     *
     * is_active and current_state answer different questions — "is this the
     * cycle the system is running" and "how far has it got" — and a cancelled
     * cycle should be neither. Leaving is_active set meant a cancelled cycle
     * still read as Active in the cycles list, and still came back from
     * loadCycle() and activeCycleId() as the cycle in charge.
     */
    private function action_deactivate_cycle(array $cycle): void
    {
        $stmt = $this->db->prepare("UPDATE academic_cycles SET is_active = 0 WHERE id = ?");
        $stmt->execute([(int)$cycle['id']]);
    }

    /**
     * Closing the decision window: settle everyone who has not answered.
     *
     * DEMO HARNESS — this is deliberate and disclosed, not a shortcut hidden in
     * the code. The system is demonstrated with more students than can be
     * logged in and clicked through by hand, and the supervisor assignment that
     * follows only sees students who ACCEPTED, so leaving everyone undecided
     * would leave nothing to assign. Instead of timing those students out, each
     * is given a simulated answer here.
     *
     * One roll of 0, 1 or 2 per student: 0 rejects, 1 and 2 accept, so roughly
     * a third decline. That keeps some seats unfilled, which is what makes the
     * second matching round meaningful.
     *
     * Two rules make this safe:
     *   - Only allocations still 'pending' are touched. A student who answered
     *     for themselves keeps their own answer, always.
     *   - Every simulated row is stamped decision_source = 'simulated', so it
     *     can be told apart from a real decision wherever decisions are shown.
     *
     * It runs on every close of the decision window, so round one and round two
     * are both settled the same way.
     */
    private function action_timeout_pending_decisions(array $cycle): void
    {
        $stmt = $this->db->prepare("
            SELECT a.id, a.offer_id
            FROM allocations a
            JOIN matching_rounds r ON r.id = a.round_id
            WHERE r.cycle_id = ? AND a.decision = 'pending'
        ");
        $stmt->execute([(int)$cycle['id']]);
        $pending = $stmt->fetchAll();

        $update = $this->db->prepare("
            UPDATE allocations
            SET decision = ?, status = ?, decision_at = NOW(), decision_source = 'simulated'
            WHERE id = ?
        ");

        foreach ($pending as $row) {
            $roll = random_int(0, 2);          // 0 = reject, 1 and 2 = accept
            if ($roll === 0) {
                $update->execute(['rejected', 'rejected', (int)$row['id']]);
            } else {
                $update->execute(['accepted', 'confirmed', (int)$row['id']]);
            }
        }

        // Seats are derived from the accepted allocations, so recount once the
        // decisions are in. A simulated rejection releases its seat for the next
        // round exactly as a real one would.
        recomputeOfferFilled($this->db, (int)$cycle['id']);
    }

    private function action_discard_current_round(array $cycle): void
    {
        $stmt = $this->db->prepare("
            SELECT id FROM matching_rounds WHERE cycle_id = ? ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([(int)$cycle['id']]);
        $round = $stmt->fetch();
        if (!$round) return;

        $stmt = $this->db->prepare("DELETE FROM matching_rounds WHERE id = ?");
        $stmt->execute([(int)$round['id']]);
    }

    private function action_publish_to_posters(array $cycle): void
    {
        $stmt = $this->db->prepare("
            SELECT DISTINCT o.posted_by_user_id AS user_id
            FROM allocations a
            JOIN matching_rounds r ON r.id = a.round_id
            JOIN internship_offers o ON o.id = a.offer_id
            WHERE r.cycle_id = ? AND a.decision = 'accepted'
        ");
        $stmt->execute([(int)$cycle['id']]);
        foreach ($stmt->fetchAll() as $row) {
            $this->notify((int)$row['user_id'],
                'Final matching results available',
                'The cycle "' . $cycle['name'] . '" has concluded. You may now view accepted student matches.',
                'success', '/dashboard.php');
        }

        // Spawn one internship-lifecycle instance per accepted placement. The
        // lifecycle engine takes over from here (agreement -> approvals ->
        // active -> closure). Idempotent: only placements without an instance
        // are created, so a manual spawn on the dashboard is harmless too.
        try {
            require_once __DIR__ . '/LifecycleStateMachine.php';
            (new LifecycleStateMachine($this->db))->spawnForCycle((int)$cycle['id']);
        } catch (Throwable $e) {
            /* non-fatal: coordinator can spawn manually from the dashboard */
        }
    }

    // ---- Notification helpers (schema: user_id,title,message,type,is_read,link,created_at) ----

    private function notify(int $userId, string $title, string $message, string $type, string $link): void
    {
        // The links handed in above are app-relative ('/applications.php').
        // The app does not live at the web root — BASE_URL is '/Internship' —
        // so a bare path sends the "Go" button to localhost/applications.php
        // and 404s. Every other page in the project already prefixes BASE_URL;
        // doing it here fixes all the cycle notifications in one place.
        if ($link !== '' && strpos($link, BASE_URL . '/') !== 0 && $link[0] === '/') {
            $link = BASE_URL . $link;
        }

        $stmt = $this->db->prepare("
            INSERT INTO notifications (user_id, title, message, type, link, is_read, created_at)
            VALUES (?, ?, ?, ?, ?, 0, NOW())
        ");
        try { $stmt->execute([$userId, $title, $message, $type, $link]); }
        catch (Exception $e) { /* non-fatal */ }
    }

    private function notifyAllOfRole(string $role, string $title, string $message, string $type, string $link): void
    {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE role = ? AND is_active = 1");
        $stmt->execute([$role]);
        foreach ($stmt->fetchAll() as $row) {
            $this->notify((int)$row['id'], $title, $message, $type, $link);
        }
    }
}