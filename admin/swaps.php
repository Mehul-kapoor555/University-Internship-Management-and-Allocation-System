<?php
/**
 * admin/swaps.php — the coordinator's swap market.
 *
 * Plan rotations, look at what they cost each host, discard the ones that
 * should not be offered, put the rest to the students, watch the answers come
 * in, and execute the ones everybody agreed to.
 *
 * Only reachable while the cycle is in SWAP_WINDOW. Before that the pool is not
 * known -- a pending placement might still become a rejection -- and after it
 * the window is shut for good.
 *
 * Nothing on this page moves a student directly. Planning is the Python engine,
 * executing is SwapExecutor, and both are called from buttons rather than from
 * a transition: an engine started inside the cycle machine's transaction
 * deadlocks against the lock that transaction holds on the cycle's row, which
 * is the same reason matching is run from a button on Cycle control.
 */
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/engine_runner.php';
require '../includes/SwapExecutor.php';
requireRole(['coordinator']);

$user = currentUser();
$activePage = 'swaps';
$swaps = new SwapExecutor($db);

// Outcome of the last POST, stashed by the redirect below.
$flash   = $_SESSION['swap_flash'] ?? null;
unset($_SESSION['swap_flash']);
$message = $flash['message'] ?? '';
$error   = $flash['error'] ?? '';
$engineResult = $flash['engine'] ?? null;

$cycle = $db->query("
    SELECT * FROM academic_cycles WHERE is_active = 1 ORDER BY id DESC LIMIT 1
")->fetch();

$inWindow = $cycle && $cycle['current_state'] === 'SWAP_WINDOW';

/* ----------------------------- actions ---------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $inWindow) {
    $action  = $_POST['action'] ?? '';
    $cycleId = (int)$cycle['id'];

    if ($action === 'run_planning') {
        $k    = (int)($_POST['tolerance_k'] ?? 3);
        $args = [
            'cycle-id'      => $cycleId,
            'tolerance-k'   => $k,
            'max-loop-size' => 3,
            'created-by'    => (int)$user['id'],
        ];
        $res = EngineRunner::run('swap', $args);

        if ($res['success']) {
            $d = $res['data'];
            $engineResult = $d;
            $message = 'Planning finished in ' . (int)$res['duration_ms'] . ' ms. '
                     . (int)($d['loops_chosen'] ?? 0) . ' rotation(s) proposed, helping '
                     . (int)($d['students_helped'] ?? 0) . ' student(s).';
        } else {
            // Surfaced, not swallowed. A planning run that quietly did nothing
            // is indistinguishable from one that found nothing.
            $error = 'The swap engine did not finish: ' . $res['error'];
        }

    } elseif ($action === 'discard') {
        $loopId = (int)($_POST['loop_id'] ?? 0);
        if ($swaps->cycleIdOfLoop($loopId) !== $cycleId) {
            $error = 'That rotation does not belong to this cycle.';
        } else {
            $res = $swaps->discard($loopId, (string)($_POST['reason'] ?? ''),
                                   isset($_POST['block_pair']));
            $message = $res['ok'] ? 'Rotation discarded.' : '';
            $error   = $res['ok'] ? '' : $res['reason'];
        }

    } elseif ($action === 'offer') {
        $loopIds = $_POST['loop_ids'] ?? [];
        $loopIds = is_array($loopIds) ? $loopIds : [];
        $ok = true;
        foreach ($loopIds as $id) {
            if ($swaps->cycleIdOfLoop((int)$id) !== $cycleId) { $ok = false; break; }
        }
        if (!$ok) {
            $error = 'One of those rotations does not belong to this cycle.';
        } else {
            $res = $swaps->offer($loopIds, (string)($_POST['respond_by'] ?? ''), (int)$user['id']);
            if ($res['ok']) {
                $message = $res['offered'] . ' rotation(s) offered. Every member has been '
                         . 'notified and emailed, and each one has to accept before anybody moves.';
                // Keep the deadline on the cycle, beside the three the schema
                // already has, so the next offer defaults to the same date.
                $db->prepare("UPDATE academic_cycles SET swap_deadline = ? WHERE id = ?")
                   ->execute([date('Y-m-d H:i:s', strtotime((string)$_POST['respond_by'])), $cycleId]);
            } else {
                $error = $res['reason'];
            }
        }

    } elseif ($action === 'simulate') {
        $roundId = (int)($_POST['swap_round_id'] ?? 0);
        $res = $swaps->simulateOutstanding($roundId);
        $executed = count(array_filter($res['outcomes'] ?? [], fn($o) => $o === 'executed'));
        $killed   = count(array_filter($res['outcomes'] ?? [], fn($o) => $o === 'cancelled'));
        $message = $res['answered'] . ' simulated answer(s): ' . $res['accepted'] . ' accepted, '
                 . $res['declined'] . ' declined. ' . $executed . ' rotation(s) went through, '
                 . $killed . ' fell through. Every generated answer is marked as simulated.';

    } elseif ($action === 'execute') {
        $loopId = (int)($_POST['loop_id'] ?? 0);
        if ($swaps->cycleIdOfLoop($loopId) !== $cycleId) {
            $error = 'That rotation does not belong to this cycle.';
        } else {
            $res = $swaps->execute($loopId);
            $message = $res['ok'] ? 'Rotation executed. Everyone in it has moved.' : '';
            $error   = $res['ok'] ? '' : $res['reason'];
        }

    } elseif ($action === 'cancel_loop') {
        $loopId = (int)($_POST['loop_id'] ?? 0);
        if ($swaps->cycleIdOfLoop($loopId) !== $cycleId) {
            $error = 'That rotation does not belong to this cycle.';
        } else {
            $res = $swaps->cancel($loopId, 'Withdrawn by the coordinator.');
            $message = $res['ok'] ? 'Rotation withdrawn. Nobody moved.' : '';
            $error   = $res['ok'] ? '' : $res['reason'];
        }

    } elseif ($action === 'cancel_expired') {
        $roundId = (int)($_POST['swap_round_id'] ?? 0);
        $n = $swaps->cancelExpired($roundId);
        $message = $n . ' rotation(s) closed because the deadline passed with somebody still silent.';
    }

    // Redirect so a reload cannot repeat an execution or a second planning run.
    $_SESSION['swap_flash'] = ['message' => $message, 'error' => $error, 'engine' => $engineResult];
    header('Location: ' . BASE_URL . '/admin/swaps.php');
    exit;
}

/* ------------------------------ the data -------------------------------- */
$rounds  = $cycle ? $swaps->rounds((int)$cycle['id']) : [];
$latest  = $rounds[0] ?? null;
$loops   = $latest ? $swaps->loops((int)$latest['id']) : [];
$blocked = $cycle ? $swaps->blockedPairs((int)$cycle['id']) : [];

$proposed = array_filter($loops, fn($l) => $l['status'] === 'proposed');
$offered  = array_filter($loops, fn($l) => $l['status'] === 'offered');
$settled  = array_filter($loops, fn($l) => in_array($l['status'], ['executed','cancelled','discarded'], true));

$outstanding = 0;
foreach ($offered as $l) {
    foreach ($l['members'] as $m) if ($m['response'] === 'pending') $outstanding++;
}

$defaultDeadline = $cycle && $cycle['swap_deadline']
    ? date('Y-m-d\TH:i', strtotime($cycle['swap_deadline']))
    : date('Y-m-d\TH:i', strtotime('+' . SWAP_RESPONSE_DAYS . ' days'));

function swapLoopBadge(string $status): string
{
    return [
        'proposed'  => 'pending',
        'offered'   => 'pending',
        'executed'  => 'accepted',
        'cancelled' => 'rejected',
        'discarded' => 'closed',
    ][$status] ?? 'pending';
}

function swapResponseBadge(string $response): string
{
    return ['accepted' => 'accepted', 'declined' => 'rejected', 'pending' => 'pending'][$response] ?? 'pending';
}

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Swap market</h1>
    <p>Students who would rather have each other's placements, rotated so that every one of them
       moves up their own list.</p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error):   ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if (!$inWindow): ?>
    <div class="card empty-state">
        <p>
            <?php if (!$cycle): ?>
                There is no cycle running, so there is nothing to swap.
            <?php else: ?>
                The swap window is not open. This cycle is at
                <strong><?= htmlspecialchars($cycle['current_state']) ?></strong>.
            <?php endif; ?>
        </p>
        <p style="font-size:13px;color:var(--slate-light);">
            Swaps run after the decision window closes and before anything else is decided. Before
            that the pool is not settled: a placement nobody has answered might still become a
            rejection, and a rejected seat belongs to nobody. Once the window closes it stays closed.
        </p>
        <p><a href="<?= BASE_URL ?>/admin/cycle-control.php">Back to Cycle control →</a></p>
    </div>
    <?php require '../includes/footer.php'; exit; ?>
<?php endif; ?>

<!-- ======================= WHY THIS EXISTS ========================= -->
<div class="card">
    <h2 class="section-heading" style="margin-top:0;">What this step does</h2>
    <p style="font-size:14px;color:var(--slate);margin-top:0;">
        The matching is <strong>stable</strong> and the verifier proved it: no single student and
        single offer would both rather have each other. That is not the same as nobody being able to
        do better. Two or three students can all move up their own lists at once by rotating seats,
        and no one of them could have reached that alone — which is exactly why the matcher cannot
        find it.
    </p>
    <p style="font-size:13px;color:var(--slate-light);margin-bottom:0;">
        <strong>Every rotation costs a host something.</strong> Because the matching is stable, a
        student who prefers another offer is always ranked below everyone that offer is already
        holding — otherwise they would have been a blocking pair. So the host receiving them always
        receives someone it ranked lower than the student it lost. That cannot be engineered away;
        the tolerance limit below is how much of it you are willing to allow.
    </p>
</div>

<!-- ========================== RUN PLANNING ========================= -->
<div class="card">
    <h2 class="section-heading" style="margin-top:0;">Plan rotations</h2>
    <form method="POST" style="display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap;margin:0;">
        <input type="hidden" name="action" value="run_planning">
        <div>
            <label for="tolerance_k" style="margin-bottom:4px;">Tolerance — places a host may drop</label>
            <select id="tolerance_k" name="tolerance_k" style="width:auto;">
                <option value="1">1 — very strict</option>
                <option value="3" selected>3 — the default</option>
                <option value="5">5 — generous</option>
                <option value="-1">No limit</option>
            </select>
        </div>
        <div>
            <label style="margin-bottom:4px;">Largest rotation</label>
            <input type="text" value="3 students" disabled style="width:auto;">
        </div>
        <button type="submit" class="btn btn-primary" style="width:auto;">Run planning</button>
    </form>
    <p style="font-size:13px;color:var(--slate-light);margin:12px 0 0;">
        A rotation of two or three students only. Longer chains need more people to agree at once,
        and one refusal ends the whole rotation, so they almost never complete.
        <?php if ($latest): ?>
            This cycle has had <strong><?= (int)$latest['run_no'] ?></strong> planning run(s);
            the limit is 5.
        <?php endif; ?>
    </p>
</div>

<!-- ===================== WHAT THE ENGINE REPORTED =================== -->
<?php if ($engineResult): $d = $engineResult; ?>
    <div class="card">
        <h2 class="section-heading" style="margin-top:0;">What the planner found</h2>
        <div class="field-row"><span>Placements in the pool</span><span><?= (int)($d['pool_size'] ?? 0) ?></span></div>
        <div class="field-row"><span>Already holding their first choice</span>
            <span><?= (int)($d['students_satisfied'] ?? 0) ?> — they have nothing they prefer, so they are never touched</span></div>
        <div class="field-row"><span>Would move if they could</span><span><?= (int)($d['students_wanting_to_move'] ?? 0) ?></span></div>
        <div class="field-row"><span>Rotations found</span><span><?= (int)($d['candidates_found'] ?? 0) ?></span></div>
        <div class="field-row"><span>Allowed after the tolerance limit</span>
            <span><?= (int)($d['candidates_allowed'] ?? 0) ?></span></div>
        <div class="field-row"><span>Chosen</span>
            <span><?= (int)($d['loops_chosen'] ?? 0) ?> rotation(s)</span></div>
        <div class="field-row"><span>Students helped</span><span><?= (int)($d['students_helped'] ?? 0) ?></span></div>
        <div class="field-row"><span>Positions gained in total</span><span><?= (int)($d['positions_gained'] ?? 0) ?></span></div>
        <div class="field-row"><span>Wanted to move, no rotation closed</span>
            <span><?= (int)($d['students_dead_ended'] ?? 0) ?></span></div>
        <div class="field-row"><span>Search</span>
            <span>
                <?php if (($d['solver'] ?? '') === 'exact'): ?>
                    Exhaustive — <?= number_format((int)($d['search_nodes'] ?? 0)) ?> combinations examined.
                    This set is the best possible.
                <?php else: ?>
                    Greedy with a local improvement pass. Too many overlapping rotations to search
                    exhaustively, so this set is good but not guaranteed best.
                <?php endif; ?>
            </span></div>
        <div class="field-row"><span>Time</span><span><?= (int)($d['duration_ms'] ?? 0) ?> ms</span></div>

        <?php if ((int)($d['students_dead_ended'] ?? 0) > 0): ?>
            <p style="font-size:13px;color:var(--slate-light);margin-bottom:0;">
                Wanting to move is not enough. Somebody has to want your seat as well, in a chain
                that comes back round to you. Where it does not, the student stays where they are.
            </p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- ======================= PROPOSED ROTATIONS ====================== -->
<?php if ($proposed): ?>
    <form method="POST" class="card">
        <input type="hidden" name="action" value="offer">
        <h2 class="section-heading" style="margin-top:0;">
            Proposed — not yet shown to anybody (<?= count($proposed) ?>)
        </h2>
        <p style="font-size:13px;color:var(--slate);margin-top:0;">
            Tick the rotations to put to the students. Anything you leave unticked stays proposed,
            and you can discard it with a reason instead.
        </p>

        <?php foreach ($proposed as $l): ?>
            <div style="border:1px solid var(--border);border-radius:6px;padding:14px;margin-bottom:14px;">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;">
                    <label style="font-weight:600;font-size:14px;">
                        <input type="checkbox" name="loop_ids[]" value="<?= (int)$l['id'] ?>" checked
                               style="width:auto;display:inline-block;margin-right:8px;">
                        <?= (int)$l['loop_size'] ?>-student rotation
                    </label>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <span class="pill"><?= (int)$l['students_helped'] ?> helped</span>
                        <span class="pill"><?= (int)$l['positions_gained'] ?> places gained</span>
                        <span class="pill" style="background:#fef9c3;color:#854d0e;">
                            worst host drop: <?= (int)$l['max_poster_drop'] ?></span>
                    </div>
                </div>

                <table style="margin-top:12px;font-size:13px;">
                    <thead>
                        <tr>
                            <th>Student</th><th>Gives up</th><th>Takes</th>
                            <th>Their ranks</th><th>The receiving host</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($l['members'] as $m): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars($m['student_name']) ?>
                                <span class="offer-meta">(<?= htmlspecialchars($m['matricola']) ?>)</span>
                            </td>
                            <td><?= htmlspecialchars($m['from_offer_title']) ?></td>
                            <td><?= htmlspecialchars($m['to_offer_title']) ?></td>
                            <td>
                                <?= (int)$m['student_rank_from'] ?> &rarr; <?= (int)$m['student_rank_to'] ?>
                                <span class="offer-meta">(+<?= (int)$m['positions_gained'] ?>)</span>
                            </td>
                            <td class="offer-meta">
                                <?= htmlspecialchars((string)$m['to_poster_name']) ?> loses its
                                #<?= (int)$m['poster_rank_out'] ?> and gains its
                                #<?= (int)$m['poster_rank_in'] ?>
                                — <strong>down <?= (int)$m['poster_drop'] ?></strong>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>

        <div style="display:flex;gap:14px;align-items:flex-end;flex-wrap:wrap;margin-top:6px;">
            <div>
                <label for="respond_by" style="margin-bottom:4px;">Members must answer by</label>
                <input type="datetime-local" id="respond_by" name="respond_by" required
                       value="<?= htmlspecialchars($defaultDeadline) ?>" style="width:auto;">
            </div>
            <button type="submit" class="btn btn-primary" style="width:auto;"
                    onclick="return confirm('Offer the ticked rotations? Every member is emailed and has to accept before anybody moves.');">
                Offer the ticked rotations
            </button>
        </div>
    </form>

    <!-- Discarding is its own form per rotation, because it carries a reason. -->
    <div class="card">
        <h2 class="section-heading" style="margin-top:0;">Discard a rotation instead</h2>
        <p style="font-size:13px;color:var(--slate);margin-top:0;">
            For what the numbers cannot know — a host that has complained, a student with an
            arrangement nobody wrote down. The reason is recorded.
        </p>
        <?php foreach ($proposed as $l): ?>
            <form method="POST" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0 0 10px;">
                <input type="hidden" name="action" value="discard">
                <input type="hidden" name="loop_id" value="<?= (int)$l['id'] ?>">
                <span style="font-size:13px;min-width:170px;">
                    <?= (int)$l['loop_size'] ?>-student rotation:
                    <?= htmlspecialchars(implode(', ', array_column($l['members'], 'student_name'))) ?>
                </span>
                <input type="text" name="reason" required placeholder="Why it should not be offered"
                       style="flex:1 1 240px;">
                <label style="font-size:12px;color:var(--slate-light);">
                    <input type="checkbox" name="block_pair" style="width:auto;display:inline-block;">
                    never propose these seats to these students again
                </label>
                <button type="submit" class="btn btn-secondary" style="width:auto;">Discard</button>
            </form>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- ========================= OFFERED — ANSWERS ===================== -->
<?php if ($offered): ?>
    <div class="card">
        <h2 class="section-heading" style="margin-top:0;">Offered — waiting on answers (<?= count($offered) ?>)</h2>
        <p style="font-size:13px;color:var(--slate);margin-top:0;">
            A rotation is all or nothing. The student taking a seat cannot move until the person in
            it leaves, so one refusal ends the whole rotation and nobody moves.
        </p>

        <?php if ($outstanding > 0): ?>
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="action" value="simulate">
                    <input type="hidden" name="swap_round_id" value="<?= (int)$latest['id'] ?>">
                    <button type="submit" class="btn btn-secondary" style="width:auto;"
                            onclick="return confirm('Answer for the <?= $outstanding ?> student(s) who have not replied? Each answer is marked as simulated and anyone who answered for themselves is left alone.');">
                        Simulate the <?= $outstanding ?> outstanding answer(s)
                    </button>
                </form>
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="action" value="cancel_expired">
                    <input type="hidden" name="swap_round_id" value="<?= (int)$latest['id'] ?>">
                    <button type="submit" class="btn btn-secondary" style="width:auto;">
                        Close anything past its deadline
                    </button>
                </form>
            </div>
            <p style="font-size:13px;color:var(--slate-light);margin-top:0;">
                Simulated answers accept <?= (int)SWAP_SIM_ACCEPT_PERCENT ?>% of the time, from a
                fixed seed so the same offer always produces the same result. The rate is higher
                than the one used for placement decisions on purpose: a rotation needs every member
                to accept, so at two-thirds each most three-way rotations would die and a run would
                often produce nothing at all.
            </p>
        <?php endif; ?>

        <?php foreach ($offered as $l): ?>
            <?php
                $pend = count(array_filter($l['members'], fn($m) => $m['response'] === 'pending'));
                $acc  = count(array_filter($l['members'], fn($m) => $m['response'] === 'accepted'));
                $dec  = count(array_filter($l['members'], fn($m) => $m['response'] === 'declined'));
            ?>
            <div style="border:1px solid var(--border);border-radius:6px;padding:14px;margin-bottom:14px;">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                    <strong style="font-size:14px;"><?= (int)$l['loop_size'] ?>-student rotation</strong>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <span class="pill" style="background:#dcfce7;color:#166534;">accepted: <?= $acc ?></span>
                        <span class="pill" style="background:#fee2e2;color:#991b1b;">declined: <?= $dec ?></span>
                        <span class="pill" style="background:#fef9c3;color:#854d0e;">no answer: <?= $pend ?></span>
                        <?php if ($l['respond_by']): ?>
                            <span class="pill">by <?= htmlspecialchars(date('d M Y, H:i', strtotime($l['respond_by']))) ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <table style="margin-top:12px;font-size:13px;">
                    <thead><tr><th>Student</th><th>Move</th><th>Answer</th><th>Answered by</th><th>When</th></tr></thead>
                    <tbody>
                    <?php foreach ($l['members'] as $m): ?>
                        <tr>
                            <td><?= htmlspecialchars($m['student_name']) ?>
                                <span class="offer-meta">(<?= htmlspecialchars($m['matricola']) ?>)</span></td>
                            <td class="offer-meta">
                                <?= htmlspecialchars($m['from_offer_title']) ?> &rarr;
                                <?= htmlspecialchars($m['to_offer_title']) ?>
                            </td>
                            <td><span class="badge badge-<?= swapResponseBadge($m['response']) ?>">
                                <?= htmlspecialchars(ucfirst($m['response'] === 'pending' ? 'not answered' : $m['response'])) ?>
                            </span></td>
                            <td>
                                <?php if ($m['response_source'] === 'simulated'): ?>
                                    <span class="pill" style="background:#fef9c3;color:#854d0e;">Simulated</span>
                                <?php elseif ($m['response_source'] === 'student'): ?>
                                    <span class="pill">Student</span>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td class="offer-meta">
                                <?= $m['responded_at'] ? htmlspecialchars(date('d M, H:i', strtotime($m['responded_at']))) : '—' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <div style="display:flex;gap:10px;margin-top:12px;flex-wrap:wrap;">
                    <?php if ($pend === 0 && $dec === 0): ?>
                        <form method="POST" style="margin:0;">
                            <input type="hidden" name="action" value="execute">
                            <input type="hidden" name="loop_id" value="<?= (int)$l['id'] ?>">
                            <button type="submit" class="btn btn-primary" style="width:auto;"
                                    onclick="return confirm('Execute this rotation? Every member moves at once, and it cannot be undone from here.');">
                                Everyone accepted — execute
                            </button>
                        </form>
                    <?php endif; ?>
                    <form method="POST" style="margin:0;">
                        <input type="hidden" name="action" value="cancel_loop">
                        <input type="hidden" name="loop_id" value="<?= (int)$l['id'] ?>">
                        <button type="submit" class="btn btn-secondary" style="width:auto;"
                                onclick="return confirm('Withdraw this rotation? Nobody moves and everyone is told.');">
                            Withdraw it
                        </button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- ============================ SETTLED ============================ -->
<?php if ($settled): ?>
    <div class="card">
        <h2 class="section-heading" style="margin-top:0;">Settled in this run (<?= count($settled) ?>)</h2>
        <table style="font-size:13px;">
            <thead><tr><th>Rotation</th><th>Students</th><th>Outcome</th><th>Why</th></tr></thead>
            <tbody>
            <?php foreach ($settled as $l): ?>
                <tr>
                    <td><?= (int)$l['loop_size'] ?>-student</td>
                    <td><?= htmlspecialchars(implode(', ', array_column($l['members'], 'student_name'))) ?></td>
                    <td><span class="badge badge-<?= swapLoopBadge($l['status']) ?>">
                        <?= htmlspecialchars(ucfirst($l['status'])) ?></span></td>
                    <td class="offer-meta">
                        <?= htmlspecialchars((string)($l['cancel_reason'] ?: $l['discard_reason'] ?: '—')) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<!-- ======================== BLOCKED PAIRS ========================== -->
<?php if ($blocked): ?>
    <div class="card">
        <h2 class="section-heading" style="margin-top:0;">Seats already refused (<?= count($blocked) ?>)</h2>
        <p style="font-size:13px;color:var(--slate);margin-top:0;">
            A refusal is narrow on purpose. It takes one seat off the table for one student, and
            they stay available for any other rotation. It is also what makes re-planning end:
            every run either moves somebody or rules something out.
        </p>
        <table style="font-size:13px;">
            <thead><tr><th>Student</th><th>Seat they will not be offered again</th><th>Source</th><th>When</th></tr></thead>
            <tbody>
            <?php foreach ($blocked as $b): ?>
                <tr>
                    <td><?= htmlspecialchars($b['student_name']) ?>
                        <span class="offer-meta">(<?= htmlspecialchars($b['matricola']) ?>)</span></td>
                    <td><?= htmlspecialchars($b['offer_title']) ?></td>
                    <td class="offer-meta">
                        <?= $b['source'] === 'student_declined' ? 'the student declined' : 'the coordinator barred it' ?>
                    </td>
                    <td class="offer-meta"><?= htmlspecialchars(date('d M, H:i', strtotime($b['blocked_at']))) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<!-- ============================ HISTORY ============================ -->
<?php if (count($rounds) > 0): ?>
    <div class="card">
        <h2 class="section-heading" style="margin-top:0;">Every planning run in this cycle</h2>
        <table style="font-size:13px;">
            <thead>
                <tr>
                    <th>Run</th><th>Tolerance</th><th>Found</th><th>Allowed</th>
                    <th>Chosen</th><th>Helped</th><th>Gained</th><th>Search</th><th>Time</th>
                    <th>Executed</th><th>Fell through</th><th>When</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rounds as $r): ?>
                <tr>
                    <td>#<?= (int)$r['run_no'] ?></td>
                    <td><?= (int)$r['tolerance_k'] < 0 ? 'none' : (int)$r['tolerance_k'] ?></td>
                    <td><?= (int)$r['candidates_found'] ?></td>
                    <td><?= (int)$r['candidates_allowed'] ?></td>
                    <td><?= (int)$r['loop_count'] ?></td>
                    <td><?= (int)$r['students_helped'] ?></td>
                    <td><?= (int)$r['positions_gained'] ?></td>
                    <td class="offer-meta"><?= $r['solver'] === 'exact' ? 'exhaustive' : 'greedy' ?></td>
                    <td class="offer-meta"><?= (int)$r['runtime_ms'] ?> ms</td>
                    <td><?= (int)$r['executed_count'] ?></td>
                    <td><?= (int)$r['cancelled_count'] ?></td>
                    <td class="offer-meta"><?= htmlspecialchars(date('d M, H:i', strtotime($r['created_at']))) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p style="font-size:13px;color:var(--slate-light);margin-bottom:0;">
            The tolerance column is what the report's measurements need: run the same pool at 1, 3,
            5 and no limit and the rows show what protecting hosts costs students.
        </p>
    </div>
<?php endif; ?>

<p style="font-size:13px;color:var(--slate-light);">
    Back to <a href="<?= BASE_URL ?>/admin/cycle-control.php">Cycle control</a> to close the swap
    window when you are done.
</p>

<?php require '../includes/footer.php'; ?>
