<?php
/**
 * admin/lifecycle-dashboard.php — the coordinator's view of every placement's
 * lifecycle.
 *
 * One card per placement, driven entirely by the FSM definition: the buttons a
 * card shows are the transitions of its current state whose trigger is
 * 'coordinator'. Nothing about who-may-do-what is hardcoded here.
 *
 * Beyond the cards the page offers what running a demo actually needs:
 *   - a cycle picker, because a finished cycle is no longer the active one
 *   - a count of placements per state
 *   - a search over student and placement
 *   - a reason box on every transition that sends work back
 *   - links to the generated documents
 *   - links that stand in for the Google Forms the lifecycle is waiting on
 */
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/LifecycleStateMachine.php';
requireRole(['coordinator']);

$me = currentUser();
$activePage = 'lifecycle';
$engine = new LifecycleStateMachine($db);
// Outcome of the last POST, stashed by the redirect below.
$flash = $_SESSION['lifecycle_flash'] ?? null;
unset($_SESSION['lifecycle_flash']);
$message = $flash['message'] ?? '';
$error   = $flash['error'] ?? '';

// ---------------------------------------------------------------------------
// Finished cycles only, the same rule Tutor assignment uses.
//
// Lifecycles are spawned on entry to FINAL_PUBLICATION, so a cycle that has
// not reached it cannot have a single placement on this page. Listing earlier
// cycles only offered choices that lead to an empty screen.
// ---------------------------------------------------------------------------
$cycles = $db->query("
    SELECT id, name, current_state, is_active, documentation_open
    FROM academic_cycles
    WHERE current_state = 'FINAL_PUBLICATION'
    ORDER BY id DESC
")->fetchAll();

// Selected cycle: whatever was asked for, else the active one, else the newest.
$cycleId = (int)($_REQUEST['cycle'] ?? 0);
$validIds = array_map(fn($c) => (int)$c['id'], $cycles);
if (!in_array($cycleId, $validIds, true)) {
    $cycleId = 0;
    foreach ($cycles as $c) {
        if ((int)$c['is_active'] === 1) { $cycleId = (int)$c['id']; break; }
    }
    if (!$cycleId && $cycles) $cycleId = (int)$cycles[0]['id'];
}
$cycle = null;
foreach ($cycles as $c) {
    if ((int)$c['id'] === $cycleId) { $cycle = $c; break; }
}

$q = trim($_REQUEST['q'] ?? '');

// ---------------------------------------------------------------------------
// Actions
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'spawn' && $cycleId) {
        $n = $engine->spawnForCycle($cycleId);
        $message = $n > 0
            ? "Spawned $n lifecycle instance(s) for accepted placements."
            : 'No new placements to spawn (every accepted placement already has a lifecycle).';

    } elseif ($action === 'open_documentation' && $cycleId) {
        // The coordinator's one gate, held at cycle level rather than per
        // placement. It cannot be opened while any placement still lacks an
        // academic tutor: the approval chain reaches the tutor, who would not
        // exist, and the placement would strand there invisible on every
        // tutor's page.
        $chk = $db->prepare("
            SELECT COUNT(*) FROM workflow_states w
            JOIN allocations a     ON a.id = w.allocation_id
            JOIN matching_rounds r ON r.id = a.round_id
            WHERE r.cycle_id = ?
              AND NOT EXISTS (SELECT 1 FROM supervisor_assignments sa
                              WHERE sa.allocation_id = w.allocation_id)
        ");
        $chk->execute([$cycleId]);
        $without = (int)$chk->fetchColumn();

        if ($without > 0) {
            $error = "$without placement(s) in this cycle still have no academic tutor. "
                   . 'Run Tutor assignment first — a student cannot start paperwork that nobody can approve.';
        } else {
            $upd = $db->prepare("UPDATE academic_cycles SET documentation_open = 1 WHERE id = ?");
            $upd->execute([$cycleId]);
            $cycle['documentation_open'] = 1;
            $message = 'Documentation is open. Every student in this cycle can now start their own paperwork.';
        }

    } elseif ($action === 'rebuild_docs' && $cycleId) {
        // Documents are rendered on entry to a state, so a placement that is
        // sitting still keeps whatever file it had when it arrived. After a
        // change to the template — letterhead, address, wording — this brings
        // every placement in the cycle up to date without moving any of them.
        $rs = $db->prepare("
            SELECT w.id FROM workflow_states w
            JOIN allocations a     ON a.id = w.allocation_id
            JOIN matching_rounds r ON r.id = a.round_id
            WHERE r.cycle_id = ?
        ");
        $rs->execute([$cycleId]);

        $done = 0;
        foreach ($rs->fetchAll() as $row) {
            if ($engine->rebuildAgreement((int)$row['id'])) $done++;
        }
        $message = "Rebuilt the agreement for $done placement(s). The previous copies were archived.";

    }

    // Redirect so a reload cannot resubmit the action. Without this, a refresh
    // fires the same transition again against whatever state the placement has
    // moved on to, which files one person's mark in another person's slot.
    // The selected cycle and search are carried through the redirect.
    $_SESSION['lifecycle_flash'] = ['message' => $message, 'error' => $error];
    header('Location: ' . $_SERVER['PHP_SELF'] . '?cycle=' . $cycleId
                        . ($q !== '' ? '&q=' . urlencode($q) : ''));
    exit;
}

// ---------------------------------------------------------------------------
// Placements in the selected cycle
// ---------------------------------------------------------------------------
$placements = [];
$counts = [];
$unspawned = 0;
$withoutTutor = 0;

if ($cycleId) {
    $sql = "
        SELECT w.id AS workflow_id, w.current_state, w.correlation_token,
               a.id AS allocation_id,
               o.title AS offer_title,
               CONCAT(pu.first_name,' ',pu.last_name) AS poster_name,
               CONCAT(su.first_name,' ',su.last_name) AS student_name,
               s.matricola,
               CONCAT(tu.first_name,' ',tu.last_name) AS tutor_name
        FROM workflow_states w
        JOIN allocations a       ON a.id = w.allocation_id
        JOIN matching_rounds r   ON r.id = a.round_id
        JOIN internship_offers o ON o.id = a.offer_id
        JOIN users pu            ON pu.id = o.posted_by_user_id
        JOIN students s          ON s.id = a.student_id
        JOIN users su            ON su.id = s.user_id
        LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
        LEFT JOIN professors prof ON prof.id = sa.professor_id
        LEFT JOIN users tu        ON tu.id = prof.user_id
        WHERE r.cycle_id = ?
    ";
    $params = [$cycleId];
    if ($q !== '') {
        $sql .= " AND (CONCAT(su.first_name,' ',su.last_name) LIKE ?
                       OR s.matricola LIKE ?
                       OR o.title LIKE ?)";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    $sql .= " ORDER BY w.id DESC";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $placements = $stmt->fetchAll();

    // State counts for the whole cycle (not filtered by the search).
    $cstmt = $db->prepare("
        SELECT w.current_state, COUNT(*) AS n
        FROM workflow_states w
        JOIN allocations a     ON a.id = w.allocation_id
        JOIN matching_rounds r ON r.id = a.round_id
        WHERE r.cycle_id = ?
        GROUP BY w.current_state
    ");
    $cstmt->execute([$cycleId]);
    foreach ($cstmt->fetchAll() as $row) {
        $counts[$row['current_state']] = (int)$row['n'];
    }

    $ustmt = $db->prepare("
        SELECT COUNT(*) FROM allocations a
        JOIN matching_rounds r ON r.id = a.round_id
        WHERE r.cycle_id = ? AND a.decision = 'accepted'
          AND a.id NOT IN (SELECT allocation_id FROM workflow_states)
    ");
    $ustmt->execute([$cycleId]);
    $unspawned = (int)$ustmt->fetchColumn();

    // Placements still waiting on an academic tutor — what blocks opening
    // documentation for the cycle.
    $tstmt = $db->prepare("
        SELECT COUNT(*) FROM workflow_states w
        JOIN allocations a     ON a.id = w.allocation_id
        JOIN matching_rounds r ON r.id = a.round_id
        WHERE r.cycle_id = ?
          AND NOT EXISTS (SELECT 1 FROM supervisor_assignments sa
                          WHERE sa.allocation_id = w.allocation_id)
    ");
    $tstmt->execute([$cycleId]);
    $withoutTutor = (int)$tstmt->fetchColumn();
}
$docOpen = $cycle ? ((int)$cycle['documentation_open'] === 1) : false;

/** Terminal states read as finished, rejection reads as closed. */
function stateBadgeClass(string $state): string
{
    if ($state === 'closed')   return 'open';
    if ($state === 'rejected') return 'closed';
    return 'pending';
}

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Internship lifecycle</h1>
    <p>Each accepted placement runs its own state machine — the twin of the cycle machine.
       Documents, forms and emails fire on entry to each state.</p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if (empty($cycles)): ?>
    <div class="card empty-state">
        <p>No cycle has reached final publication yet. Placements enter their lifecycle at that point,
           so there is nothing here until a cycle is finished.</p>
    </div>
<?php else: ?>

    <!-- Cycle picker + search ------------------------------------------------>
    <div class="card">
        <form method="get" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;margin:0;">
            <div>
                <label for="cycle" style="display:block;font-size:13px;margin-bottom:4px;">Cycle</label>
                <select name="cycle" id="cycle" style="width:auto;min-width:240px;">
                    <?php foreach ($cycles as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === $cycleId ? ' selected' : '' ?>>
                            <?= htmlspecialchars($c['name']) ?><?= (int)$c['is_active'] === 1 ? ' (active)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="q" style="display:block;font-size:13px;margin-bottom:4px;">Search</label>
                <input type="text" name="q" id="q" value="<?= htmlspecialchars($q) ?>"
                       placeholder="Student, matricola or placement" style="width:auto;min-width:260px;">
            </div>
            <button type="submit" class="btn btn-primary" style="width:auto;">Show</button>
            <?php if ($q !== ''): ?>
                <a href="?cycle=<?= $cycleId ?>" style="font-size:13px;">Clear search</a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Where the cycle's placements stand ---------------------------------->
    <?php if ($counts): ?>
        <div class="card">
            <h3 style="margin:0 0 10px;">Where the placements stand</h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <?php foreach ($engine->allStates() as $stateKey => $stateDef): ?>
                    <?php if (empty($counts[$stateKey])) continue; ?>
                    <span class="badge badge-<?= stateBadgeClass($stateKey) ?>">
                        <?= htmlspecialchars($stateDef['label']) ?>: <?= (int)$counts[$stateKey] ?>
                    </span>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($unspawned > 0): ?>
        <div class="card" style="border-left:4px solid #d97706;">
            <p style="margin:0 0 12px;"><?= $unspawned ?> accepted placement(s) in this cycle have no lifecycle yet.</p>
            <form method="post" style="margin:0;">
                <input type="hidden" name="action" value="spawn">
                <input type="hidden" name="cycle" value="<?= $cycleId ?>">
                <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                <button type="submit" class="btn btn-primary" style="width:auto;">Spawn lifecycle instances</button>
            </form>
        </div>
    <?php endif; ?>

    <!-- The coordinator's one gate: open documentation for the whole cycle --->
    <?php if ($cycleId && $unspawned === 0 && !empty($counts)): ?>
        <div class="card" style="border-left:4px solid <?= $docOpen ? '#16a34a' : '#d97706' ?>;">
            <h3 style="margin:0 0 8px;">Documentation</h3>
            <?php if ($docOpen): ?>
                <p style="margin:0;font-size:14px;">
                    Open. Every student in this cycle can start their own paperwork from
                    <em>My placement</em>; each one signs when they are ready.
                </p>
            <?php else: ?>
                <p style="margin:0 0 12px;font-size:14px;">
                    Closed. Students cannot start their paperwork yet. Opening it is one click for the
                    whole cycle — after that each student starts their own.
                </p>
                <?php if ($withoutTutor > 0): ?>
                    <div class="alert alert-error" style="font-size:13px;">
                        <?= $withoutTutor ?> placement(s) still have no academic tutor. Documentation cannot open
                        until every one does — the approval step straight after it would have nobody to email.
                        Run <a href="<?= BASE_URL ?>/admin/supervisor-assignments.php">Tutor assignment</a> first.
                    </div>
                <?php else: ?>
                    <form method="post" style="margin:0;"
                          onsubmit="return confirm('Open documentation for this cycle? Students will be able to start their paperwork.');">
                        <input type="hidden" name="action" value="open_documentation">
                        <input type="hidden" name="cycle" value="<?= $cycleId ?>">
                        <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                        <button type="submit" class="btn btn-primary" style="width:auto;">Open documentation for this cycle</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>

            <!--
                A document is rendered when a placement ENTERS a state, so one
                that is sitting still keeps the file it arrived with. After a
                change to the template this brings them all up to date without
                moving anything. The signatures are re-applied unchanged.
            -->
            <div style="margin-top:16px;border-top:1px solid var(--border,#e2e0d8);padding-top:14px;">
                <form method="post" style="margin:0;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
                    <input type="hidden" name="action" value="rebuild_docs">
                    <input type="hidden" name="cycle" value="<?= $cycleId ?>">
                    <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                    <button type="submit" class="btn btn-secondary" style="width:auto;">Rebuild agreements</button>
                    <span style="font-size:13px;color:var(--slate-light);">
                        Re-renders every agreement in this cycle from the current template, keeping the
                        signatures. Use it after changing the letterhead — placements that are not moving
                        keep their old file otherwise.
                    </span>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if (empty($placements)): ?>
        <div class="card empty-state">
            <p><?= $q !== ''
                ? 'No placement in this cycle matches that search.'
                : 'No placements in the lifecycle yet. Spawn instances once students have accepted.' ?></p>
        </div>
    <?php else: ?>
        <?php
            // Split the list in two. Everything a coordinator must act on
            // today goes above; the rest is a reference table underneath.
            //
            // The old page put a full card per placement into one feed, which
            // meant scrolling past twenty internships to approve one. The
            // actions themselves now live in the placement file, so a row here
            // only has to say which placement it is and get you there.
            $waiting = [];
            $rest    = [];
            foreach ($placements as $p) {
                $coordTrans = array_filter(
                    $engine->availableTransitions($p['current_state']),
                    fn($t) => ($t['trigger'] ?? 'user') === 'coordinator'
                );
                if ($coordTrans) { $p['_actions'] = $coordTrans; $waiting[] = $p; }
                else             { $rest[] = $p; }
            }
        ?>

        <?php if ($waiting): ?>
            <div class="card" style="border-left:4px solid var(--unime-blue, #1F4E8C);">
                <h2 style="font-size:15px;margin:0 0 4px;">
                    Waiting on you<span class="offer-meta"> — <?= count($waiting) ?></span>
                </h2>
                <p class="offer-meta" style="margin-bottom:12px;">
                    These cannot move until you decide. Open the placement file to read the
                    evidence and act.
                </p>
                <table style="font-size:13px;">
                    <?php foreach ($waiting as $p): $wfId = (int)$p['workflow_id'];
                          $def = $engine->stateDef($p['current_state']); ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($p['student_name']) ?></strong>
                                <span class="offer-meta">· <?= htmlspecialchars($p['matricola']) ?></span>
                                <div class="offer-meta"><?= htmlspecialchars($p['offer_title']) ?></div>
                            </td>
                            <td style="white-space:nowrap;">
                                <span class="badge badge-<?= stateBadgeClass($p['current_state']) ?>">
                                    <?= htmlspecialchars($def['label'] ?? $p['current_state']) ?>
                                </span>
                            </td>
                            <td class="offer-meta">
                                <?= htmlspecialchars(implode(' · ', array_column($p['_actions'], 'label'))) ?>
                            </td>
                            <td style="text-align:right;white-space:nowrap;">
                                <a class="btn btn-primary" style="width:auto;"
                                   href="<?= BASE_URL ?>/admin/placement-file.php?id=<?= $wfId ?>">Open &rarr;</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 style="font-size:15px;margin:0 0 4px;">
                <?= $waiting ? 'Everything else' : 'All placements' ?><span
                    class="offer-meta"> — <?= count($rest) ?></span>
            </h2>
            <p class="offer-meta" style="margin-bottom:12px;">
                Nothing here needs you right now. Use the search above to find one.
            </p>

            <?php if (!$rest): ?>
                <p class="offer-meta">None.</p>
            <?php else: ?>
                <table style="font-size:13px;">
                    <tr>
                        <th>Student</th><th>Placement</th><th>Host</th>
                        <th>Academic tutor</th><th>State</th><th></th>
                    </tr>
                    <?php foreach ($rest as $p): $wfId = (int)$p['workflow_id'];
                          $def = $engine->stateDef($p['current_state']); ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars($p['student_name']) ?>
                                <div class="offer-meta"><?= htmlspecialchars($p['matricola']) ?></div>
                            </td>
                            <td><?= htmlspecialchars($p['offer_title']) ?></td>
                            <td><?= htmlspecialchars($p['poster_name']) ?></td>
                            <td><?= $p['tutor_name'] !== null
                                    ? htmlspecialchars($p['tutor_name'])
                                    : '<span style="color:#b45309;">not assigned</span>' ?></td>
                            <td style="white-space:nowrap;">
                                <span class="badge badge-<?= stateBadgeClass($p['current_state']) ?>">
                                    <?= htmlspecialchars($def['label'] ?? $p['current_state']) ?>
                                </span>
                            </td>
                            <td style="text-align:right;white-space:nowrap;">
                                <a class="btn btn-secondary" style="width:auto;"
                                   href="<?= BASE_URL ?>/admin/placement-file.php?id=<?= $wfId ?>">Open</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>

<?php endif; ?>

<?php require '../includes/footer.php'; ?>
