<?php
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/engine_runner.php';
requireRole(['coordinator']);

$user = currentUser();
$activePage = 'supervisor-assignments';
$message = '';
$error = '';
$runStats = null;

/*
 * Which cycle are we assigning academic tutors for?
 *
 * Tutors are assigned once a cycle has finished, so the choice is a list
 * of finished cycles rather than whatever happens to be running. A cycle that
 * has reached Final publication has had all its matching rounds and all its
 * accept/reject decisions, so the set of placements needing a tutor is
 * settled and will not move under us.
 *
 * This used to read the active cycle instead. That broke as soon as finishing
 * a cycle started retiring it: the page could no longer see the very cycles it
 * exists to work on, and said there was no active cycle.
 */
$finishedCycles = $db->query("
    SELECT id, name, start_date
    FROM academic_cycles
    WHERE current_state = 'FINAL_PUBLICATION'
    ORDER BY id DESC
")->fetchAll();

// The chosen cycle survives a POST, so the buttons act on what is on screen.
$requestedId = (int)($_POST['cycle_id'] ?? $_GET['cycle_id'] ?? 0);
$validIds    = array_map(static fn($c) => (int)$c['id'], $finishedCycles);

if ($requestedId && in_array($requestedId, $validIds, true)) {
    $selectedId = $requestedId;
} else {
    // Nothing asked for, or something that is not a finished cycle: fall back
    // to the most recent one so the page always opens on something useful.
    $selectedId = $validIds[0] ?? 0;
}

$activeCycle = null;
foreach ($finishedCycles as $c) {
    if ((int)$c['id'] === $selectedId) { $activeCycle = $c; break; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $activeCycle) {
    $action = $_POST['action'] ?? '';

    // Once every placement in a finished cycle has a tutor, the result is
    // published: students, tutors and hosts have all been told who they are
    // working with, and the lifecycle emails its approvals to those people.
    // Running the optimiser again would silently reshuffle them. The buttons
    // are hidden in that case, but hiding a button is not a rule — this is.
    if ($action === 'optimize' || $action === 'preview') {
        $chk = $db->prepare("
            SELECT COUNT(*) FROM allocations a
            JOIN matching_rounds r ON r.id = a.round_id
            WHERE r.cycle_id = ? AND a.decision = 'accepted'
              AND NOT EXISTS (SELECT 1 FROM supervisor_assignments sa
                              WHERE sa.allocation_id = a.id)
        ");
        $chk->execute([(int)$activeCycle['id']]);
        if ((int)$chk->fetchColumn() === 0) {
            $error = 'Tutors for this cycle have already been published. '
                   . 'Clear the assignments first if they genuinely need to be redone.';
            $action = '';
        }
    }

    if ($action === 'optimize' || $action === 'preview') {
        $args = ['cycle-id' => (int)$activeCycle['id']];
        if ($action === 'preview') {
            $args['dry-run'] = '1';
        }
        // EngineRunner emits "--key value" pairs. The optimizer accepts
        // --dry-run as a valued flag, so preview sends --dry-run 1 (compute
        // only) while optimize sends no dry-run arg at all (defaults to write).
        $result = EngineRunner::run('supervisor_optimizer', $args);

        if ($result['success']) {
            $runStats = $result['data'];
            // The engine no longer touches professors.current_load; recount it
            // from this cycle's assignments. A dry run writes nothing, so there
            // is nothing to recount after a preview.
            if ($action === 'optimize') {
                recomputeProfessorLoad($db, (int)$activeCycle['id']);
            }
            $verb = ($action === 'preview') ? 'Preview' : 'Optimization';
            $message = $verb . " complete in {$result['duration_ms']} ms. "
                     . "Greedy cost {$runStats['greedy_cost']} → final {$runStats['total_cost']} "
                     . "({$runStats['swaps_applied']} swap" . ($runStats['swaps_applied'] == 1 ? '' : 's') . " applied).";
        } else {
            $error = 'Optimizer failed: ' . $result['error'];
        }

    } elseif ($action === 'clear') {
        // Undo assignments for this cycle (also roll back the load counters).
        $db->beginTransaction();
        try {
            $db->prepare("
                DELETE sa FROM supervisor_assignments sa
                JOIN allocations a     ON a.id = sa.allocation_id
                JOIN matching_rounds r ON r.id = a.round_id
                WHERE r.cycle_id = ?
            ")->execute([(int)$activeCycle['id']]);

            // Recount from what is left rather than subtracting what was
            // removed. Subtracting relies on the stored number having been
            // right in the first place; counting does not.
            recomputeProfessorLoad($db, (int)$activeCycle['id']);
            $db->commit();
            $message = 'Tutor assignments cleared for this cycle.';
        } catch (Throwable $e) {
            $db->rollBack();
            $error = 'Could not clear assignments: ' . $e->getMessage();
        }
    }
}

// ---- Data for display -------------------------------------------------------

// Accepted placements in the active cycle + their current academic tutor (if any)
$placements = [];
$assignedCount = 0;
$pendingCount = 0;
if ($activeCycle) {
    $stmt = $db->prepare("
        SELECT a.id AS allocation_id,
               o.title AS offer_title, o.domain,
               CONCAT(su.first_name, ' ', su.last_name) AS student_name,
               s.matricola,
               sa.cost_score,
               CONCAT(pu.first_name, ' ', pu.last_name) AS professor_name,
               p.department
        FROM allocations a
        JOIN matching_rounds r   ON r.id = a.round_id
        JOIN internship_offers o ON o.id = a.offer_id
        JOIN students s          ON s.id = a.student_id
        JOIN users su            ON su.id = s.user_id
        LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
        LEFT JOIN professors p   ON p.id = sa.professor_id
        LEFT JOIN users pu       ON pu.id = p.user_id
        WHERE r.cycle_id = ? AND a.decision = 'accepted'
        ORDER BY (sa.allocation_id IS NULL) DESC, o.title
    ");
    $stmt->execute([(int)$activeCycle['id']]);
    $placements = $stmt->fetchAll();
    foreach ($placements as $p) {
        if ($p['professor_name']) { $assignedCount++; } else { $pendingCount++; }
    }
}

// Professor load overview
// Load shown is load IN THE CHOSEN CYCLE, counted from the assignments
// themselves, so picking a different cycle in the dropdown shows that cycle's
// numbers rather than whatever the stored counter happens to hold.
$profLoadStmt = $db->prepare("
    SELECT CONCAT(u.first_name, ' ', u.last_name) AS name, p.department,
           p.supervision_capacity, p.is_available,
           (SELECT COUNT(*)
              FROM supervisor_assignments sa
              JOIN allocations a     ON a.id = sa.allocation_id
              JOIN matching_rounds r ON r.id = a.round_id
             WHERE sa.professor_id = p.id AND r.cycle_id = ?) AS current_load
    FROM professors p
    JOIN users u ON u.id = p.user_id
    ORDER BY current_load DESC, name
");
$profLoadStmt->execute([(int)$selectedId]);
$profLoad = $profLoadStmt->fetchAll();

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Academic tutor assignment</h1>
    <p>Assigns an academic tutor to every accepted placement using a
       greedy construction followed by swap-improvement local search, minimising
       total domain-distance and load-imbalance cost.</p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error):   ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if (!$activeCycle): ?>
    <div class="card empty-state">
        <p>No cycle has finished yet. Tutors are assigned once a cycle reaches
           Final publication, so run one through to the end on
           <a href="<?= BASE_URL ?>/admin/cycle-control.php">Cycle control</a> first.</p>
    </div>
<?php else: ?>

    <div class="card">
        <h3 style="margin-top:0;">Choose a cycle</h3>
        <p style="font-size:13px;color:var(--slate);margin-top:0;">
            Only finished cycles are listed. A cycle that has reached Final publication
            has settled every round and every decision, so the list of placements needing
            a tutor will not change under you.
        </p>
        <form method="GET" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin:0;">
            <div style="flex:1 1 280px;">
                <label for="cycle_id" style="margin:0 0 6px;">Finished cycle</label>
                <select id="cycle_id" name="cycle_id" style="margin:0;" onchange="this.form.submit();">
                    <?php foreach ($finishedCycles as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $selectedId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['name']) ?>
                            (started <?= htmlspecialchars(date('d M Y', strtotime($c['start_date']))) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><button type="submit" class="btn btn-secondary" style="width:auto;">Show</button></noscript>
        </form>
    </div>

    <div class="card">
        <h3>Cycle "<?= htmlspecialchars($activeCycle['name']) ?>"</h3>
        <div class="field-row"><span>Accepted placements</span><span><?= count($placements) ?></span></div>
        <div class="field-row"><span>Tutor assigned</span><span><?= $assignedCount ?></span></div>
        <div class="field-row"><span>Awaiting tutor</span><span><?= $pendingCount ?></span></div>

        <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;">
            <?php if ($pendingCount > 0): ?>
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="action" value="preview">
                    <input type="hidden" name="cycle_id" value="<?= (int)$selectedId ?>">
                    <button type="submit" class="btn btn-primary" style="width:auto;">
                        Preview the assignment
                    </button>
                </form>
                <?php /* Deliberately secondary: the intended route is Preview
                         first, look at the proposal, then accept it from there.
                         This stays for when you already know what you want. */ ?>
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="action" value="optimize">
                    <input type="hidden" name="cycle_id" value="<?= (int)$selectedId ?>">
                    <button type="submit" class="btn btn-secondary" style="width:auto;"
                        onclick="return confirm('Assign tutors now, without previewing the proposal first?');">
                        Assign without previewing
                    </button>
                </form>
            <?php elseif (count($placements) === 0): ?>
                <p style="color:var(--slate);margin:0;">
                    No accepted placements yet — students must accept their matches first.
                </p>
            <?php else: ?>
                <div style="margin:0;">
                    <span class="badge badge-accepted">Published</span>
                    <p style="color:var(--slate);margin:8px 0 0;font-size:13px;">
                        All <?= $assignedCount ?> placements in this cycle have their academic tutor, and
                        everyone has been notified. The assignment cannot be run again — the approval chain
                        emails these tutors, so reshuffling them now would move the paperwork under people
                        who are already working on it. The result is below.
                    </p>
                </div>
            <?php endif; ?>
            <?php if ($assignedCount > 0): ?>
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="action" value="clear">
                    <input type="hidden" name="cycle_id" value="<?= (int)$selectedId ?>">
                    <button type="submit" class="btn btn-secondary" style="width:auto;"
                        onclick="return confirm('Clear all tutor assignments for this cycle and reset tutoring loads?');">
                        ✗ Clear assignments
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($runStats): ?>
        <div class="card">
            <h3>Optimiser result</h3>
            <div class="field-row"><span>Placements considered</span><span><?= (int)$runStats['placements'] ?></span></div>
            <div class="field-row"><span>Professors available</span><span><?= (int)$runStats['professors_available'] ?></span></div>
            <div class="field-row"><span>Total tutoring capacity</span><span><?= (int)$runStats['total_capacity'] ?></span></div>
            <div class="field-row"><span>Greedy cost</span><span><?= htmlspecialchars($runStats['greedy_cost']) ?></span></div>
            <div class="field-row"><span>Final cost (after swaps)</span><span><?= htmlspecialchars($runStats['total_cost']) ?></span></div>
            <div class="field-row"><span>Improvement from swaps</span><span><?= htmlspecialchars($runStats['improvement']) ?> over <?= (int)$runStats['swaps_applied'] ?> swap(s)</span></div>
            <div class="field-row"><span>Unassigned (no capacity)</span><span><?= (int)$runStats['unassigned'] ?></span></div>
            <?php if (isset($runStats['avg_domain_distance'])): ?>
                <div class="field-row">
                    <span>Average subject fit</span>
                    <span><?= number_format((float)$runStats['avg_domain_distance'], 2) ?>
                        <span class="offer-meta">lower is better; about 0.40 is a strong match here</span></span>
                </div>
                <div class="field-row">
                    <span>Professors given work</span>
                    <span><?= (int)$runStats['professors_used'] ?> of <?= (int)$runStats['professors_available'] ?></span>
                </div>
            <?php endif; ?>
            <p style="font-size:12px;color:var(--slate-light);margin:10px 0 0;">
                The two cost figures are the optimiser's own score. They are worth comparing with
                each other to see what the swap pass gained, but not read on their own: the load
                half of the score rises as professors fill up, so a well-spread assignment can
                score higher than a lopsided one. Average subject fit is the readable measure.
            </p>
            <?php if (!empty($runStats['dry_run'])): ?>
                <div class="alert" style="margin-top:12px;background:#fef9c3;color:#854d0e;">
                    Nothing has been written. This is what would happen — review it below,
                    then accept it or walk away.
                </div>
            <?php endif; ?>
        </div>

        <?php
        /* --------------------------------------------------------------------
           The proposal itself.

           This is the part that was missing: a preview used to report totals and
           no names, so there was nothing to actually review before committing.
           The engine now returns the pairs it chose and the two halves of each
           cost, so a pairing can be explained rather than scored.

           Worst subject fit is sorted to the top by the engine, so anything that
           looks wrong is the first thing on screen.
        -------------------------------------------------------------------- */
        $proposed = $runStats['proposed'] ?? [];

        /* Bands calibrated against what this system actually produces.
         *
         * The distance compares a professor's biography with a job
         * description. Those are different kinds of writing, so even a perfect
         * subject match never approaches zero -- real values here run from
         * about 0.40 to 0.75. The first version of these bands was written
         * against an abstract 0-to-1 scale, which made "Excellent" unreachable
         * and labelled a mobile placement going to the mobile professor as
         * merely "Good". Read them as "within this system", not as a
         * percentage. */
        $fitLabel = static function (?float $d): array {
            if ($d === null)  return ['—', 'badge-pending'];
            if ($d < 0.45)    return ['Strong', 'badge-open'];
            if ($d < 0.55)    return ['Good',   'badge-open'];
            if ($d < 0.65)    return ['Fair',   'badge-draft'];
            return ['Weak', 'badge-rejected'];
        };
        ?>

        <?php if (!empty($proposed)): ?>
            <div class="card">
                <h3 style="margin-top:0;">
                    <?= !empty($runStats['dry_run']) ? 'Proposed academic tutors' : 'Academic tutors assigned' ?>
                </h3>
                <p style="font-size:13px;color:var(--slate);margin-top:0;">
                    Sorted worst subject fit first. <strong>Subject fit</strong> is how close the
                    professor’s expertise is to the placement — the number compares two pieces of
                    writing, so even a perfect match sits around 0.40 rather than 0.
                    <strong>Runner-up</strong> is who would have got it otherwise, so you can see
                    whether the choice was obvious or nearly a coin toss. <strong>Load</strong> is
                    how many that professor ends up with. Subject fit is weighed four times as
                    heavily as load.
                </p>
                <table>
                    <thead>
                        <tr><th>Student</th><th>Placement</th><th>Academic tutor</th>
                            <th>Subject fit</th><th>Runner-up</th><th>Load</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($proposed as $r):
                        [$label, $badge] = $fitLabel(isset($r['domain_distance']) ? (float)$r['domain_distance'] : null); ?>
                        <tr>
                            <td><?= htmlspecialchars((string)$r['student_name']) ?></td>
                            <td><?= htmlspecialchars((string)$r['offer_title']) ?>
                                <span class="offer-meta"><?= htmlspecialchars((string)($r['domain'] ?? '')) ?></span></td>
                            <td>
                                <?php if ($r['professor_name']): ?>
                                    <?= htmlspecialchars($r['professor_name']) ?>
                                <?php else: ?>
                                    <span class="badge badge-rejected">Nobody available</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $badge ?>"><?= $label ?></span>
                                <?php if (isset($r['domain_distance'])): ?>
                                    <span class="offer-meta"><?= number_format((float)$r['domain_distance'], 2) ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:12px;color:var(--slate-light);">
                                <?php if (!empty($r['runner_up_name'])): ?>
                                    <?= htmlspecialchars($r['runner_up_name']) ?>
                                    <span class="offer-meta">
                                        <?= number_format((float)$r['runner_up_distance'], 2) ?>,
                                        <?= (int)$r['runner_up_load'] ?> of <?= (int)$r['runner_up_capacity'] ?>
                                        <?php /* Close only when the SUBJECT match was nearly tied.
                                                 Comparing total cost put this flag on 0.42-vs-0.70
                                                 pairs, because a full professor's load penalty
                                                 closed a gap that subject fit had opened wide. */ ?>
                                        <?= ((float)$r['runner_up_fit_gap'] < 0.05) ? ' — close call' : '' ?>
                                    </span>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td style="font-size:12px;color:var(--slate-light);">
                                <?= isset($r['professor_capacity'])
                                    ? (int)$r['professor_final_load'] . ' of ' . (int)$r['professor_capacity']
                                    : '—' ?>
                            </td>
                            <td style="font-size:12px;color:var(--slate-light);">
                                <?= !empty($r['moved_by_swap']) ? 'moved by a swap' : '' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <?php /* ---- how phase two changed things ---- */ ?>
                <?php $swapList = $runStats['swaps'] ?? []; ?>
                <details style="margin-top:16px;">
                    <summary style="cursor:pointer;font-size:14px;">See how this was decided</summary>
                    <div style="font-size:13px;color:var(--slate);margin-top:10px;">
                        <p style="margin-top:0;">
                            The optimiser runs in two passes. First it walks the placements in
                            order and gives each one the best professor still free — quick, but
                            short-sighted, because an early placement can take a professor a
                            later one needed far more. Total after that pass:
                            <strong><?= htmlspecialchars($runStats['greedy_cost']) ?></strong>.
                        </p>
                        <?php if (empty($swapList)): ?>
                            <p>
                                The second pass looked for two placements that would both be better
                                off trading tutors and found none, so the first pass was already
                                the best arrangement it could reach. Final total
                                <strong><?= htmlspecialchars($runStats['total_cost']) ?></strong>.
                            </p>
                        <?php else: ?>
                            <p>
                                The second pass then looked for two placements that would both be
                                better off trading tutors, and applied the best trade it could
                                find, over and over, until no trade helped. It made
                                <strong><?= count($swapList) ?></strong>, bringing the total down to
                                <strong><?= htmlspecialchars($runStats['total_cost']) ?></strong>
                                — an improvement of <?= htmlspecialchars($runStats['improvement']) ?>.
                            </p>
                            <ol style="margin:0;padding-left:20px;">
                                <?php foreach ($swapList as $s): ?>
                                    <li style="margin-bottom:8px;">
                                        <strong><?= htmlspecialchars((string)$s['student_a']) ?></strong>
                                        and
                                        <strong><?= htmlspecialchars((string)$s['student_b']) ?></strong>
                                        traded tutors:
                                        <?= htmlspecialchars((string)$s['professor_a_before']) ?> ⇄
                                        <?= htmlspecialchars((string)$s['professor_b_before']) ?>,
                                        saving <?= htmlspecialchars((string)$s['saved']) ?>.
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                    </div>
                </details>

                <?php if (!empty($runStats['dry_run'])): ?>
                    <div style="margin-top:18px;display:flex;gap:10px;flex-wrap:wrap;">
                        <form method="POST" style="margin:0;">
                            <input type="hidden" name="action" value="optimize">
                            <input type="hidden" name="cycle_id" value="<?= (int)$selectedId ?>">
                            <button type="submit" class="btn btn-primary" style="width:auto;">
                                Accept this assignment
                            </button>
                        </form>
                        <a href="<?= BASE_URL ?>/admin/supervisor-assignments.php?cycle_id=<?= (int)$selectedId ?>"
                           class="btn btn-secondary" style="width:auto;">Discard</a>
                    </div>
                    <p style="font-size:12px;color:var(--slate-light);margin:8px 0 0;">
                        Accepting runs the same calculation again and saves the result. The
                        optimiser is deterministic, so you get exactly what is shown above.
                    </p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <h2 style="margin-top:32px;font-size:18px;">Placements &amp; academic tutors</h2>
    <?php if (empty($placements)): ?>
        <div class="card empty-state"><p>No accepted placements in this cycle yet.</p></div>
    <?php else: ?>
        <div class="card">
            <table>
                <thead>
                    <tr><th>Placement</th><th>Student</th><th>Domain</th><th>Academic tutor</th><th>Cost</th><th>Document</th></tr>
                </thead>
                <tbody>
                <?php foreach ($placements as $p): ?>
                    <tr>
                        <td><?= htmlspecialchars($p['offer_title']) ?></td>
                        <td><?= htmlspecialchars($p['student_name']) ?> <span class="offer-meta">(<?= htmlspecialchars($p['matricola']) ?>)</span></td>
                        <td><?= htmlspecialchars($p['domain'] ?? '—') ?></td>
                        <td>
                            <?php if ($p['professor_name']): ?>
                                <?= htmlspecialchars($p['professor_name']) ?>
                                <span class="offer-meta"><?= htmlspecialchars($p['department']) ?></span>
                            <?php else: ?>
                                <span class="badge badge-pending">Unassigned</span>
                            <?php endif; ?>
                        </td>
                        <td><?= $p['cost_score'] !== null ? htmlspecialchars(number_format((float)$p['cost_score'], 4)) : '—' ?></td>
                        <td>
                            <?php if ($p['professor_name']): ?>
                                <a href="<?= BASE_URL ?>/admin/generate-document.php?type=agreement&allocation_id=<?= (int)$p['allocation_id'] ?>"
                                   target="_blank" class="offer-meta">Agreement PDF</a>
                            <?php else: ?>
                                <span class="offer-meta">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <h2 style="margin-top:32px;font-size:18px;">Tutoring load</h2>
    <div class="card">
        <table>
            <thead><tr><th>Professor</th><th>Department</th><th>Tutees / Capacity</th><th>Available</th></tr></thead>
            <tbody>
            <?php foreach ($profLoad as $pl): ?>
                <tr>
                    <td><?= htmlspecialchars($pl['name']) ?></td>
                    <td><?= htmlspecialchars($pl['department']) ?></td>
                    <td><?= (int)$pl['current_load'] ?> / <?= (int)$pl['supervision_capacity'] ?></td>
                    <td><?= $pl['is_available'] ? '<span class="badge badge-open">Yes</span>' : '<span class="badge badge-closed">No</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

<?php endif; ?>

<?php require '../includes/footer.php'; ?>
