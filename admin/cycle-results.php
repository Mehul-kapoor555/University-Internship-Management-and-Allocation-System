<?php
/**
 * admin/cycle-results.php — what one cycle produced.
 *
 * Cycle control runs the active cycle and Academic cycles records the steps it
 * took. Neither answers the plain question "what came out of it", and once a
 * cycle is no longer active there was nowhere to read its results at all.
 *
 * Read-only. Every figure is scoped to this cycle: the pool is the students who
 * submitted preferences in it, and matches, decisions and tutors are joined
 * through this cycle's rounds.
 */
require '../includes/db.php';
require '../includes/auth.php';
requireRole(['coordinator']);

$activePage = 'cycles';

$cycleId = (int)($_GET['id'] ?? 0);
if (!$cycleId) {
    $row = $db->query("SELECT id FROM academic_cycles WHERE is_active = 1 ORDER BY id DESC LIMIT 1")->fetch();
    $cycleId = $row ? (int)$row['id'] : 0;
}

$cycle = null;
if ($cycleId) {
    $stmt = $db->prepare("SELECT * FROM academic_cycles WHERE id = ?");
    $stmt->execute([$cycleId]);
    $cycle = $stmt->fetch();
}

if (!$cycle) {
    header('Location: ' . BASE_URL . '/admin/cycles.php');
    exit;
}

// ---------------------------------------------------------------------------
// The pool: students who submitted preferences in this cycle.
// ---------------------------------------------------------------------------
$stmt = $db->prepare("SELECT COUNT(DISTINCT student_id) FROM student_preferences WHERE cycle_id = ?");
$stmt->execute([$cycleId]);
$poolSize = (int)$stmt->fetchColumn();

// ---------------------------------------------------------------------------
// Rounds. matching_rounds carries no number of its own, so a round's number in
// this cycle is its position in the cycle's own ordering.
// ---------------------------------------------------------------------------
$stmt = $db->prepare("
    SELECT r.*, (SELECT COUNT(*) FROM allocations a WHERE a.round_id = r.id) AS n_alloc
    FROM matching_rounds r
    WHERE r.cycle_id = ?
    ORDER BY r.id ASC
");
$stmt->execute([$cycleId]);
$rounds = $stmt->fetchAll();

$roundNumber = [];
foreach ($rounds as $i => $r) {
    $roundNumber[(int)$r['id']] = $i + 1;
}

// ---------------------------------------------------------------------------
// Allocations, with the academic tutor where one has been assigned.
// ---------------------------------------------------------------------------
$stmt = $db->prepare("
    SELECT a.id, a.round_id, a.decision, a.decision_source, a.decision_at,
           o.title AS offer_title, o.type,
           CONCAT(pu.first_name,' ',pu.last_name) AS poster_name,
           CONCAT(su.first_name,' ',su.last_name) AS student_name,
           s.matricola,
           CONCAT(tu.first_name,' ',tu.last_name) AS tutor_name,
           w.current_state
    FROM allocations a
    JOIN matching_rounds r   ON r.id = a.round_id
    JOIN internship_offers o ON o.id = a.offer_id
    JOIN users pu            ON pu.id = o.posted_by_user_id
    JOIN students s          ON s.id = a.student_id
    JOIN users su            ON su.id = s.user_id
    LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
    LEFT JOIN professors prof ON prof.id = sa.professor_id
    LEFT JOIN users tu        ON tu.id = prof.user_id
    LEFT JOIN workflow_states w ON w.allocation_id = a.id
    WHERE r.cycle_id = ?
    ORDER BY a.round_id ASC, su.last_name ASC
");
$stmt->execute([$cycleId]);
$allocations = $stmt->fetchAll();

$decisionCounts = ['accepted' => 0, 'rejected' => 0, 'timed_out' => 0, 'pending' => 0];
$withTutor = 0;
foreach ($allocations as $a) {
    $d = $a['decision'] ?? 'pending';
    if (isset($decisionCounts[$d])) $decisionCounts[$d]++;
    if ($a['tutor_name'] !== null) $withTutor++;
}

// ---------------------------------------------------------------------------
// Unmatched: in the pool, never allocated in this cycle. One allocation is one
// turn whatever the student did with it — the same rule the matching engine and
// the integrity checker use.
// ---------------------------------------------------------------------------
$stmt = $db->prepare("
    SELECT s.matricola, CONCAT(u.first_name,' ',u.last_name) AS name, s.program
    FROM students s
    JOIN users u ON u.id = s.user_id
    WHERE s.id IN (SELECT student_id FROM student_preferences WHERE cycle_id = ?)
      AND s.id NOT IN (
          SELECT a.student_id FROM allocations a
          JOIN matching_rounds r ON r.id = a.round_id
          WHERE r.cycle_id = ?
      )
    ORDER BY u.last_name ASC
");
$stmt->execute([$cycleId, $cycleId]);
$unmatched = $stmt->fetchAll();

$state = $cycle['current_state'] ?? 'DRAFT';
$stageLabel = ucwords(strtolower(str_replace('_', ' ', $state)));
$stageClass = $state === 'CANCELLED' ? 'rejected'
            : ($state === 'FINAL_PUBLICATION' ? 'accepted' : 'open');

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Results — <?= htmlspecialchars($cycle['name']) ?></h1>
    <p>
        <?= htmlspecialchars($cycle['start_date']) ?> to <?= htmlspecialchars($cycle['end_date']) ?>
        · <span class="badge badge-<?= $stageClass ?>"><?= htmlspecialchars($stageLabel) ?></span>
        <?php if ($cycle['is_active']): ?> <span class="pill">Running now</span><?php endif; ?>
    </p>
</div>

<div class="card">
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn btn-secondary" style="width:auto;" href="<?= BASE_URL ?>/admin/cycles.php?id=<?= $cycleId ?>">Cycle history</a>
        <a class="btn btn-secondary" style="width:auto;" href="<?= BASE_URL ?>/admin/lifecycle-dashboard.php?cycle=<?= $cycleId ?>">Internship lifecycle</a>
        <a class="btn btn-secondary" style="width:auto;" href="<?= BASE_URL ?>/admin/supervisor-assignments.php">Tutor assignment</a>
    </div>
</div>

<!-- Headline figures ------------------------------------------------------->
<div class="card">
    <h2 class="section-heading" style="margin-top:0;">Summary</h2>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <span class="badge badge-open">Students in pool: <?= $poolSize ?></span>
        <span class="badge badge-open">Rounds run: <?= count($rounds) ?></span>
        <span class="badge badge-open">Placements made: <?= count($allocations) ?></span>
        <span class="badge badge-accepted">Accepted: <?= $decisionCounts['accepted'] ?></span>
        <span class="badge badge-rejected">Declined: <?= $decisionCounts['rejected'] ?></span>
        <span class="badge badge-pending">Timed out: <?= $decisionCounts['timed_out'] ?></span>
        <span class="badge badge-pending">Awaiting decision: <?= $decisionCounts['pending'] ?></span>
        <span class="badge badge-rejected">Unmatched: <?= count($unmatched) ?></span>
        <span class="badge badge-open">Tutors assigned: <?= $withTutor ?> of <?= $decisionCounts['accepted'] ?></span>
    </div>
</div>

<!-- Rounds ----------------------------------------------------------------->
<div class="card">
    <h2 class="section-heading" style="margin-top:0;">Rounds</h2>
    <?php if (empty($rounds)): ?>
        <p style="font-size:13px;color:var(--slate-light);">No matching round has been run in this cycle.</p>
    <?php else: ?>
        <table>
            <thead><tr><th>Round</th><th>Status</th><th>Blocking pairs</th><th>Placements</th><th>Run at</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rounds as $r): ?>
                <tr>
                    <td>Round <?= $roundNumber[(int)$r['id']] ?></td>
                    <td>
                        <?php $rs = $r['status']; ?>
                        <span class="badge badge-<?= $rs === 'stable' || $rs === 'published' ? 'accepted' : ($rs === 'unstable' ? 'rejected' : 'pending') ?>">
                            <?= htmlspecialchars(ucfirst($rs)) ?>
                        </span>
                    </td>
                    <td><?= $r['status'] === 'pending' || $r['status'] === 'running' ? '—' : (int)$r['blocking_pairs'] ?></td>
                    <td><?= (int)$r['n_alloc'] ?></td>
                    <td style="font-size:12px;color:var(--slate);">
                        <?= $r['run_at'] ? htmlspecialchars(date('d M Y, H:i', strtotime($r['run_at']))) : '—' ?>
                    </td>
                    <td>
                        <?php if ((int)$r['n_alloc'] > 0): ?>
                            <a href="<?= BASE_URL ?>/admin/matching-visualizer.php?round_id=<?= (int)$r['id'] ?>">How it matched →</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<!-- Placements ------------------------------------------------------------->
<div class="card">
    <h2 class="section-heading" style="margin-top:0;">Placements</h2>
    <?php if (empty($allocations)): ?>
        <p style="font-size:13px;color:var(--slate-light);">Nothing was placed in this cycle.</p>
    <?php else: ?>
        <table>
            <thead><tr><th>Student</th><th>Matricola</th><th>Placement</th><th>Host</th><th>Round</th><th>Decision</th><th>Academic tutor</th><th>Lifecycle</th></tr></thead>
            <tbody>
            <?php foreach ($allocations as $a): ?>
                <?php
                    $d = $a['decision'] ?? 'pending';
                    $dCls = $d === 'accepted' ? 'accepted' : ($d === 'rejected' ? 'rejected' : 'pending');
                    $dLabel = $d === 'rejected' ? 'Declined' : ucwords(str_replace('_', ' ', $d));
                ?>
                <tr>
                    <td><?= htmlspecialchars($a['student_name']) ?></td>
                    <td style="font-size:12px;color:var(--slate);"><?= htmlspecialchars($a['matricola']) ?></td>
                    <td><?= htmlspecialchars($a['offer_title']) ?></td>
                    <td style="font-size:12px;color:var(--slate);"><?= htmlspecialchars($a['poster_name']) ?></td>
                    <td><?= $roundNumber[(int)$a['round_id']] ?? '—' ?></td>
                    <td><span class="badge badge-<?= $dCls ?>"><?= htmlspecialchars($dLabel) ?></span></td>
                    <td style="font-size:12px;">
                        <?= $a['tutor_name'] !== null
                            ? htmlspecialchars($a['tutor_name'])
                            : '<span style="color:var(--slate-light);">—</span>' ?>
                    </td>
                    <td style="font-size:12px;color:var(--slate);">
                        <?= $a['current_state'] !== null
                            ? htmlspecialchars(ucwords(str_replace('_', ' ', $a['current_state'])))
                            : '—' ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<!-- Unmatched -------------------------------------------------------------->
<div class="card">
    <h2 class="section-heading" style="margin-top:0;">Unmatched students</h2>
    <?php if (empty($unmatched)): ?>
        <p style="font-size:13px;color:var(--slate-light);">
            Every student who submitted preferences in this cycle was placed.
        </p>
    <?php else: ?>
        <p style="font-size:13px;color:var(--slate-light);margin-top:0;">
            In the pool for this cycle but never allocated in it. With more students than seats,
            some remain unmatched after the final round.
        </p>
        <table>
            <thead><tr><th>Student</th><th>Matricola</th><th>Programme</th></tr></thead>
            <tbody>
            <?php foreach ($unmatched as $u): ?>
                <tr>
                    <td><?= htmlspecialchars($u['name']) ?></td>
                    <td style="font-size:12px;color:var(--slate);"><?= htmlspecialchars($u['matricola']) ?></td>
                    <td style="font-size:12px;color:var(--slate);"><?= htmlspecialchars($u['program']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require '../includes/footer.php'; ?>
