<?php
/**
 * student/my-placement.php — the student's view of their own placement.
 *
 * Read-only except for the forms. A student never fires a transition from a
 * button: their submissions arrive through the webhook, exactly as a real
 * Google Form would, and the lifecycle moves itself.
 *
 * What the student needs to see, and now does:
 *   - who their academic tutor is
 *   - every document generated about their placement, downloadable
 *   - who the placement is waiting on, in one plain line
 *   - when a revision is requested, the reason for it
 *   - while final documents are being collected, which of the three are in
 */
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/webhook_config.php';
require '../includes/assessment_render.php';
require '../includes/LifecycleStateMachine.php';
requireRole(['student']);

$me = currentUser();
$activePage = 'my-placement';
$engine = new LifecycleStateMachine($db);

$student = $db->prepare("SELECT id FROM students WHERE user_id = ?");
$student->execute([$me['id']]);
$sRow = $student->fetch();
$studentId = $sRow['id'] ?? null;

// Outcome of the last POST, stashed by the redirect below.
$flash = $_SESSION['lifecycle_flash'] ?? null;
unset($_SESSION['lifecycle_flash']);
$message = $flash['message'] ?? '';
$error   = $flash['error'] ?? '';

// A student fires three transitions and no more: starting their paperwork,
// signing the agreement, and signing it again after a correction. They sign
// first because they are the one certifying the details are correct.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $studentId) {

    $wfId  = (int)($_POST['workflow_id'] ?? 0);
    $trans = $_POST['transition'] ?? 'begin_documentation';
    $sig   = $_POST['signature'] ?? '';

    // Ownership, the cycle gate and the tutor, all in one check: the workflow
    // must be this student's, its cycle must have documentation open, and the
    // placement must have an academic tutor for the chain to reach.
    $own = $db->prepare("
        SELECT w.id
        FROM workflow_states w
        JOIN allocations a      ON a.id = w.allocation_id
        JOIN matching_rounds r  ON r.id = a.round_id
        JOIN academic_cycles c  ON c.id = r.cycle_id
        WHERE w.id = ?
          AND a.student_id = ?
          AND c.documentation_open = 1
          AND EXISTS (SELECT 1 FROM supervisor_assignments sa
                      WHERE sa.allocation_id = w.allocation_id)
    ");
    $own->execute([$wfId, $studentId]);

    if (!$own->fetch()) {
        $error = 'That placement is not ready for you right now.';
    } elseif ($trans === 'upload_final_report') {
        // The final report is the one document the student produces rather
        // than signs, so it arrives as a PDF upload. It still satisfies its
        // leg of the same three-way join as the two form submissions.
        $res = $engine->uploadFinalReport(
            $wfId, (int)$me['id'], $me['name'], $_FILES['report'] ?? []
        );
        if ($res['ok']) {
            $message = $res['fired']
                ? 'Report received. That was the last of the three closing documents.'
                : 'Report received. The placement closes once the other closing documents arrive.';
        } else {
            $error = $res['reason'];
        }
    } elseif ($trans === 'begin_closure') {
        // Closure starts with the student, because it starts with the report
        // they wrote — nobody else can know it is ready. The transition and
        // the upload happen together: the button says "Begin closure" both
        // times the student presses it, and the second press carries the file.
        $res = $engine->fire($wfId, 'begin_closure', 'user', (int)$me['id'], null);

        if (!$res['ok']) {
            $error = $res['reason'];
        } else {
            $up = $engine->uploadFinalReport(
                $wfId, (int)$me['id'], $me['name'], $_FILES['report'] ?? []
            );
            if ($up['ok']) {
                $message = $up['fired']
                    ? 'Closure begun and your report received. That was the last of the three closing documents.'
                    : 'Closure begun and your report received. Your internship closes once the '
                      . 'evaluations from your supervisor and tutor arrive.';
            } else {
                // The placement has already moved to final documents, which is
                // a legitimate place to sit — the upload box is waiting there.
                $error = 'Closure has begun, but the report did not upload: ' . $up['reason'];
            }
        }

    } elseif ($trans === 'begin_documentation') {
        $res = $engine->fire($wfId, 'begin_documentation', 'user', (int)$me['id'], null);
        $message = $res['ok'] ? 'Your paperwork has started. Read the agreement below, then sign it.' : '';
        $error   = $res['ok'] ? '' : $res['reason'];
    } else {
        $res = $engine->approveWithSignature(
            $wfId, $trans, (int)$me['id'],
            $me['name'], $sig, null
        );
        $message = $res['ok'] ? 'Signed. Your agreement has gone to the supervisor.' : '';
        $error   = $res['ok'] ? '' : $res['reason'];
    }

    // Redirect so a reload cannot resubmit the approval. Without this, a
    // refresh fires the same transition again against whatever state the
    // placement has moved on to, which files one person's mark in another
    // person's signature slot.
    $_SESSION['lifecycle_flash'] = ['message' => $message, 'error' => $error];
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

$placements = [];
if ($studentId) {
    $stmt = $db->prepare("
        SELECT w.id AS workflow_id, w.current_state, w.correlation_token,
               o.title AS offer_title, o.location, o.duration_months,
               CONCAT(pu.first_name,' ',pu.last_name) AS poster_name,
               CONCAT(tu.first_name,' ',tu.last_name) AS tutor_name,
               prof.department AS tutor_department,
               c.name AS cycle_name, c.documentation_open
        FROM workflow_states w
        JOIN allocations a       ON a.id = w.allocation_id
        JOIN matching_rounds r   ON r.id = a.round_id
        JOIN academic_cycles c   ON c.id = r.cycle_id
        JOIN internship_offers o ON o.id = a.offer_id
        JOIN users pu            ON pu.id = o.posted_by_user_id
        LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
        LEFT JOIN professors prof ON prof.id = sa.professor_id
        LEFT JOIN users tu        ON tu.id = prof.user_id
        WHERE a.student_id = ?
        ORDER BY w.id DESC
    ");
    $stmt->execute([$studentId]);
    $placements = $stmt->fetchAll();
}

/**
 * Nothing the student does is a Google Form any more.
 *
 * Signing happens in the app because a signature has to know exactly who gave
 * it. The final report is a document the student writes, so it is uploaded as
 * a PDF. The two forms that remain belong to the host and the academic tutor.
 */
function studentFormFor(string $state): ?array
{
    return null;
}

/** The approval the student signs in this state, if any: [transition, label]. */
function studentSignFor(string $state): ?array
{
    return [
        'doc_pending' => ['student_approve',  'Sign and send to the supervisor'],
        'revising'    => ['student_resubmit', 'Sign and send to the supervisor'],
    ][$state] ?? null;
}

/**
 * One plain sentence: who is this placement waiting on right now?
 * 'allocated' depends on the cycle gate and the tutor, so it is passed in.
 */
function waitingOn(string $state, bool $canStart = false, bool $hasTutor = true): string
{
    if ($state === 'allocated') {
        if (!$hasTutor) return 'Waiting on the university to assign your academic tutor.';
        return $canStart
            ? 'Ready — you can start your paperwork now.'
            : 'Waiting on the coordinator to open documentation for your cycle.';
    }
    return [
        'doc_pending'                  => 'Waiting on you to read the agreement and sign it.',
        'awaiting_supervisor_approval' => 'Waiting on your supervisor to sign the agreement.',
        'awaiting_tutor_approval'      => 'Waiting on your academic tutor to sign the agreement.',
        'awaiting_coord_approval'      => 'Waiting on the coordinator, who signs last.',
        'active'                       => 'Nothing to do — your internship is running.',
        'final_docs'                   => 'Waiting on the three closing documents.',
        'awaiting_final_approval'      => 'Waiting on the coordinator to close the internship.',
        'revising'                     => 'Waiting on you to correct the details and sign again.',
        'rejected'                     => 'This placement was closed without completing.',
        'closed'                       => 'Complete. Your certificate is below.',
    ][$state] ?? '';
}

function stateBadgeClass(string $state): string
{
    if ($state === 'closed')   return 'open';
    if ($state === 'rejected') return 'closed';
    return 'pending';
}

require '../includes/header.php';
?>

<div class="page-header">
    <h1>My placement</h1>
    <p>Track your internship from agreement through to completion.</p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if (empty($placements)): ?>
    <div class="card empty-state">
        <p>You have no active placement yet. Once you accept a match and the coordinator begins
           documentation, it will appear here.</p>
    </div>
<?php else: ?>
    <?php foreach ($placements as $p): ?>
        <?php
            $state = $p['current_state'];
            $def   = $engine->stateDef($state);
            $label = $def['label'] ?? $state;
            $wfId  = (int)$p['workflow_id'];

            $missing = $state === 'final_docs' ? $engine->finalJoinMissing($wfId) : [];

            $hasTutor = ($p['tutor_name'] !== null);
            $canStart = $state === 'allocated'
                        && (int)$p['documentation_open'] === 1
                        && $hasTutor;

            // The upload disappears once the report is in, the same way the
            // form link used to.
            $needsReport = $state === 'final_docs' && in_array('final_report', $missing, true);

            $hist = $engine->history($wfId);

            // When a revision is pending, show the reason the reviewer gave.
            $revisionReason = null;
            if ($state === 'revising') {
                foreach (array_reverse($hist) as $h) {
                    if ($h['to_state'] === 'revising') { $revisionReason = $h['comment']; break; }
                }
            }

            $docRows = $engine->documents($wfId);
            $sigs    = $engine->liveSignatures($wfId);
            $sign    = studentSignFor($state);

            // The student reads their own evaluation. It is a record about
            // them, so withholding it in the page would not withhold it in
            // law. Read-only, and it does not hold up closure: if they
            // disagree they take it up with the coordinator.
            $evaluation = null;
            if (in_array($state, ['final_docs', 'awaiting_final_approval', 'closed'], true)) {
                $ev = $db->prepare("
                    SELECT payload, created_at FROM form_submissions
                    WHERE workflow_id = ? AND form_kind = 'company_evaluation'
                    ORDER BY id DESC LIMIT 1
                ");
                $ev->execute([$wfId]);
                $evaluation = $ev->fetch() ?: null;
            }
        ?>
        <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
                <div>
                    <strong><?= htmlspecialchars($p['offer_title']) ?></strong>
                    <div class="offer-meta">
                        Host: <?= htmlspecialchars($p['poster_name']) ?>
                        <?php if ($p['location']): ?> · <?= htmlspecialchars($p['location']) ?><?php endif; ?>
                        <?php if ($p['duration_months']): ?> · <?= (int)$p['duration_months'] ?> month(s)<?php endif; ?>
                        · <?= htmlspecialchars($p['cycle_name']) ?>
                    </div>
                    <div class="offer-meta" style="margin-top:2px;">
                        Academic tutor:
                        <?php if ($p['tutor_name'] !== null): ?>
                            <strong><?= htmlspecialchars($p['tutor_name']) ?></strong><?php
                                if ($p['tutor_department']): ?> · <?= htmlspecialchars($p['tutor_department']) ?><?php endif; ?>
                        <?php else: ?>
                            not assigned yet
                        <?php endif; ?>
                    </div>
                </div>
                <span class="badge badge-<?= stateBadgeClass($state) ?>"><?= htmlspecialchars($label) ?></span>
            </div>

            <?php if (!empty($def['description'])): ?>
                <p style="font-size:13px;color:var(--slate-light);margin-top:10px;"><?= htmlspecialchars($def['description']) ?></p>
            <?php endif; ?>

            <?php if ($w = waitingOn($state, $canStart, $hasTutor)): ?>
                <p style="font-size:13px;margin-top:6px;"><strong><?= htmlspecialchars($w) ?></strong></p>
            <?php endif; ?>

            <?php if ($canStart): ?>
                <form method="post" style="margin:10px 0 0;"
                      onsubmit="return confirm('Start your paperwork? Your agreement will be generated for you to read and sign.');">
                    <input type="hidden" name="workflow_id" value="<?= $wfId ?>">
                    <input type="hidden" name="transition" value="begin_documentation">
                    <button type="submit" class="btn btn-primary" style="width:auto;">Start my paperwork</button>
                </form>
            <?php endif; ?>

            <?php if ($sigs): ?>
                <div style="margin-top:10px;font-size:13px;">
                    Signed so far:
                    <?php foreach (['student'=>'You','supervisor'=>'Supervisor','tutor'=>'Academic tutor','coordinator'=>'Coordinator'] as $role => $lbl): ?>
                        <?php if (isset($sigs[$role])): ?>
                            <span class="badge badge-open"><?= $lbl ?> ✓</span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($evaluation): ?>
                <div class="card" style="margin-top:14px;background:var(--cream, #faf8f3);">
                    <strong style="font-size:13px;">Your supervisor's evaluation</strong>
                    <?php
                        // This used to print the stored JSON straight onto the
                        // page. Rendering it against the questions it answers
                        // costs the same and is the difference between a record
                        // and a debug dump.
                        $evForm = assessmentForm('company_evaluation');
                        $evAns  = json_decode((string)$evaluation['payload'], true) ?: [];
                    ?>
                    <?php if ($evForm): ?>
                        <table style="margin:10px 0 0;font-size:13px;">
                            <?php foreach ($evForm['questions'] as $q): ?>
                                <?php if (in_array($q['id'], ['respondent','student','placement'], true)) continue; ?>
                                <?php if ($q['type'] === 'grid'): ?>
                                    <?php foreach ($q['rows'] as $rk => $rl):
                                        $code = assessmentScaleCode($evAns[$q['id']][$rk] ?? ''); ?>
                                        <tr>
                                            <td style="color:var(--slate-light);width:56%;"><?= htmlspecialchars($rl) ?></td>
                                            <td><?= $code === '' ? '—'
                                                    : htmlspecialchars($code . ' — ' . assessmentScale()[$code]) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td style="color:var(--slate-light);width:56%;vertical-align:top;">
                                            <?= htmlspecialchars($q['label']) ?></td>
                                        <td><?= nl2br(htmlspecialchars(
                                                assessmentReadable($q, $evAns[$q['id']] ?? ''))) ?></td>
                                    </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </table>
                    <?php endif; ?>
                    <p class="offer-meta" style="margin-top:8px;">
                        Submitted <?= htmlspecialchars(date('d M Y', strtotime($evaluation['created_at']))) ?>.
                        If anything here is wrong, contact the internship coordinator.
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($revisionReason): ?>
                <div class="alert alert-error" style="margin-top:12px;font-size:13px;">
                    <strong>What needs changing:</strong> <?= htmlspecialchars($revisionReason) ?>
                </div>
            <?php endif; ?>

            <?php if ($state === 'final_docs'): ?>
                <div style="margin-top:10px;font-size:13px;">
                    Closing documents:
                    <?php foreach (['final_report'=>'Your report','company_evaluation'=>'Host evaluation','professor_assessment'=>'Tutor assessment'] as $k => $lbl): ?>
                        <span class="badge badge-<?= in_array($k, $missing, true) ? 'pending' : 'open' ?>">
                            <?= $lbl ?><?= in_array($k, $missing, true) ? '' : ' ✓' ?>
                        </span>
                    <?php endforeach; ?>
                    <p style="margin-top:8px;color:var(--slate-light);">
                        Your internship closes once all three are in, whichever arrives last.
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($sign): ?>
                <p style="font-size:13px;margin-top:12px;">
                    <strong>Read the agreement above before you sign.</strong>
                    You are confirming the details are correct — which is why every correction later
                    comes back to you.
                </p>
                <?php
                    $sigWorkflowId = $wfId;
                    $sigTransition = $sign[0];
                    $sigPdfUrl     = $engine->agreementUrl($wfId);
                    $sigLabel      = $sign[1];
                    include '../includes/signature_pad.php';
                ?>
            <?php endif; ?>

            <?php /* Closure begins here, with the student, because it begins
                      with the report they wrote. One button, pressed twice:
                      the first press reveals the file box, the second sends
                      both the transition and the file. Same label both times —
                      a second name for the same action is a second thing to
                      understand. */ ?>
            <?php if ($state === 'active'): ?>
                <div style="margin-top:14px;padding:14px;border:1px solid var(--border-strong,#94a3b8);border-radius:8px;">
                    <strong style="font-size:13px;">Finished your internship?</strong>
                    <p style="font-size:13px;color:var(--slate-light);margin:6px 0 10px;">
                        Begin closure when your final report is written. Your supervisor and
                        academic tutor are asked for their assessments at the same time.
                    </p>
                    <form method="post" enctype="multipart/form-data" id="closure-form"
                          style="margin:0;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                        <input type="hidden" name="workflow_id" value="<?= $wfId ?>">
                        <input type="hidden" name="transition" value="begin_closure">

                        <div id="closure-upload" hidden
                             style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                            <label style="font-size:13px;color:var(--slate);">
                                Your final report — PDF, up to 10&nbsp;MB
                            </label>
                            <input type="file" name="report" accept="application/pdf,.pdf"
                                   id="closure-file" style="width:auto;font-size:13px;">
                        </div>

                        <button type="submit" class="btn btn-primary" style="width:auto;">Begin closure</button>
                    </form>
                </div>
                <script>
                (function () {
                    // First press opens the file box; only the second submits.
                    // Revealing it inline keeps this one action on one screen
                    // instead of bouncing the student through a second page.
                    var form   = document.getElementById('closure-form');
                    var box    = document.getElementById('closure-upload');
                    var file   = document.getElementById('closure-file');
                    if (!form || !box || !file) return;

                    form.addEventListener('submit', function (ev) {
                        if (box.hidden) {
                            ev.preventDefault();
                            box.hidden = false;
                            file.required = true;
                            file.focus();
                            return;
                        }
                        if (!file.value) { ev.preventDefault(); file.focus(); }
                    });
                })();
                </script>
            <?php endif; ?>

            <?php if ($needsReport): ?>
                <div style="margin-top:14px;padding:14px;border:1px solid var(--border-strong,#94a3b8);border-radius:8px;">
                    <strong style="font-size:13px;">Upload your final report</strong>
                    <p style="font-size:13px;color:var(--slate-light);margin:6px 0 10px;">
                        A PDF, up to 10 MB. You can upload again to replace it until the placement closes.
                    </p>
                    <form method="post" enctype="multipart/form-data"
                          style="margin:0;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                        <input type="hidden" name="workflow_id" value="<?= $wfId ?>">
                        <input type="hidden" name="transition" value="upload_final_report">
                        <input type="file" name="report" accept="application/pdf,.pdf" required
                               style="width:auto;font-size:13px;">
                        <button type="submit" class="btn btn-primary" style="width:auto;">Upload report</button>
                    </form>
                </div>
            <?php endif; ?>

            <?php if ($docRows): ?>
                <div style="margin-top:14px;font-size:13px;">
                    <strong>Your documents</strong>
                    <div style="margin-top:6px;display:flex;gap:8px;flex-wrap:wrap;">
                        <?php foreach ($docRows as $d): ?>
                            <a class="btn btn-secondary" style="width:auto;" target="_blank"
                               href="<?= BASE_URL ?>/document.php?id=<?= (int)$d['id'] ?>">
                                <?= htmlspecialchars(str_replace('_', ' ', $d['doc_type'])) ?>
                                (<?= htmlspecialchars($d['format']) ?>)
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php /* Received assessments, shown in every state. The join badges
                      only appear while the placement is collecting final
                      documents, which left an assessment submitted at any other
                      moment with nothing to show for it. */ ?>
            <?php $subs = $engine->submissions($wfId); if ($subs): ?>
                <div style="margin-top:14px;font-size:13px;">
                    <strong>Assessments received</strong>
                    <ul style="margin:6px 0 0;padding-left:18px;color:var(--slate-light);">
                        <?php foreach ($subs as $sub): ?>
                            <li>
                                <?= htmlspecialchars(LifecycleStateMachine::submissionLabel($sub['form_kind'])) ?>
                                — <?= htmlspecialchars($sub['submitted_by'] ?: 'Unknown') ?>,
                                <?= htmlspecialchars(date('j M Y, H:i', strtotime($sub['created_at']))) ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <details style="margin-top:14px;">
                <summary style="cursor:pointer;font-size:13px;color:var(--slate);">Progress so far</summary>
                <?php if ($hist): ?>
                    <table style="margin-top:10px;">
                        <thead><tr><th>Step</th><th>Note</th><th>When</th></tr></thead>
                        <tbody>
                        <?php foreach ($hist as $h): ?>
                            <tr>
                                <td><?= htmlspecialchars($engine->stateDef($h['to_state'])['label'] ?? $h['to_state']) ?></td>
                                <td class="offer-meta"><?= htmlspecialchars($h['comment'] ?? '—') ?></td>
                                <td class="offer-meta"><?= htmlspecialchars(date('d M H:i', strtotime($h['created_at']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p class="offer-meta" style="margin-top:8px;">Nothing has happened yet.</p>
                <?php endif; ?>
            </details>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require '../includes/footer.php'; ?>
