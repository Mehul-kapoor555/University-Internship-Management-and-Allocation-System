<?php
/**
 * admin/placement-file.php — everything known about one placement.
 *
 * The lifecycle dashboard is a list: it shows many placements shallowly, which
 * is right for steering but wrong for deciding. Closing an internship is the
 * one irreversible judgement in the system — it issues a certificate that says
 * the University vouches for what happened — and it was being made from a
 * state badge and two filenames.
 *
 * This page is the opposite shape: one placement, in full. The assessments as
 * the supervisor and tutor actually answered them, question by question. Every
 * document including the drafts that were superseded. Every signature
 * including those voided by a revision. The complete transition history.
 *
 * It is deliberately read-only. The signing and approving still happen on the
 * dashboard, where the signature canvas lives; duplicating that flow here
 * would mean two code paths that can disagree about who signed what. This page
 * answers "should I?", the dashboard does "yes".
 *
 * Nothing here is filtered for relevance. A withdrawn version is part of the
 * record: a coordinator asking whether this internship really happened as
 * described is entitled to see what was taken back, not only what stands.
 */
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/webhook_config.php';
require '../includes/assessment_render.php';
require '../includes/LifecycleStateMachine.php';
requireRole(['coordinator']);

$activePage = 'lifecycle';

$me     = currentUser();
$engine = new LifecycleStateMachine($db);
$wfId   = (int)($_POST['workflow_id'] ?? ($_GET['id'] ?? 0));

/** Which transitions must say why. A step that sends work back always does. */
function needsReason(string $key): bool
{
    return str_contains($key, 'reject') || $key === 'abandon';
}

// ---------------------------------------------------------------------------
// Every coordinator decision is taken here, on the page that shows the
// evidence for it. The dashboard used to carry these forms too; two pages
// firing the same transitions is two code paths that can disagree about who
// signed what, which is how a signature once landed in the wrong slot.
// ---------------------------------------------------------------------------
$message = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'fire') {
    $trans   = $_POST['transition'] ?? '';
    $comment = trim($_POST['comment'] ?? '') ?: null;
    $sig     = $_POST['signature'] ?? '';

    // The coordinator signs the agreement last. Everything else they do —
    // closing the internship, sending documents back — is a decision, not a
    // signature on that document.
    $res = $trans === 'coord_approve'
        ? $engine->approveWithSignature($wfId, $trans, (int)$me['id'], $me['name'], $sig, $comment)
        : $engine->fire($wfId, $trans, 'user', (int)$me['id'], $comment);

    if ($res['ok']) {
        $d = $engine->stateDef($res['new_state']);
        $message = 'Done. The placement is now: ' . ($d['label'] ?? $res['new_state']) . '.';
    } else {
        $error = $res['reason'];
    }

    // Redirect so a reload cannot fire the same transition twice against a
    // placement that has already moved on.
    $_SESSION['placement_flash'] = ['message' => $message, 'error' => $error];
    header('Location: ' . $_SERVER['PHP_SELF'] . '?id=' . $wfId);
    exit;
}

$flash   = $_SESSION['placement_flash'] ?? null;
unset($_SESSION['placement_flash']);
$message = $flash['message'] ?? '';
$error   = $flash['error'] ?? '';

// ---------------------------------------------------------------------------
// One query for the whole context. LEFT JOINs throughout: a placement with no
// tutor yet, or a host that is a professor rather than a company, is a normal
// state of affairs and must still open.
// ---------------------------------------------------------------------------
$stmt = $db->prepare("
    SELECT w.id AS workflow_id, w.current_state, w.correlation_token, w.updated_at,
           a.id AS allocation_id, a.allocated_at, a.status AS allocation_status,

           su.first_name AS s_first, su.last_name AS s_last, su.email AS student_email,
           s.matricola, s.program, s.enrollment_year, s.total_cfu, s.gpa,

           o.id AS offer_id, o.title AS offer_title, o.description AS offer_description,
           o.domain, o.type AS offer_type, o.location, o.duration_months,
           o.is_remote, o.start_date AS offer_start,

           pu.first_name AS h_first, pu.last_name AS h_last, pu.email AS host_email,
           c.company_name, c.industry, c.website, c.contact_phone,

           tu.first_name AS t_first, tu.last_name AS t_last, tu.email AS tutor_email,
           prof.department AS tutor_department,

           cy.id AS cycle_id, cy.name AS cycle_name, cy.start_date AS cycle_start,
           cy.end_date AS cycle_end
    FROM workflow_states w
    JOIN allocations a        ON a.id = w.allocation_id
    JOIN students s           ON s.id = a.student_id
    JOIN users su             ON su.id = s.user_id
    JOIN internship_offers o  ON o.id = a.offer_id
    JOIN users pu             ON pu.id = o.posted_by_user_id
    LEFT JOIN companies c     ON c.user_id = pu.id
    JOIN matching_rounds r    ON r.id = a.round_id
    JOIN academic_cycles cy   ON cy.id = r.cycle_id
    LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
    LEFT JOIN professors prof ON prof.id = sa.professor_id
    LEFT JOIN users tu        ON tu.id = prof.user_id
    WHERE w.id = ?
    LIMIT 1
");
$stmt->execute([$wfId]);
$p = $stmt->fetch();

if (!$p) {
    header('Location: ' . BASE_URL . '/admin/lifecycle-dashboard.php');
    exit;
}

$state    = $p['current_state'];
$def      = $engine->stateDef($state) ?? ['label' => $state, 'description' => ''];
$studentName = trim($p['s_first'] . ' ' . $p['s_last']);
$hostName    = $p['company_name'] ?: trim($p['h_first'] . ' ' . $p['h_last']);
$tutorName   = $p['t_first'] !== null ? trim($p['t_first'] . ' ' . $p['t_last']) : null;

$subs    = $engine->submissionsWithAnswers($wfId);
$docs    = $engine->allDocuments($wfId);
$sigs    = $engine->allSignatures($wfId);
$hist    = $engine->history($wfId);
$missing = $state === 'final_docs' ? $engine->finalJoinMissing($wfId) : [];

// The coordinator's own pending step, if there is one. Named here rather than
// inferred in the markup so the prompt and the link cannot disagree.
// What the coordinator may do here comes from the FSM, never from a list in
// this file: a transition appears as a button precisely when its trigger is
// 'coordinator' and the placement is in a state that offers it.
$coordTrans = array_filter(
    $engine->availableTransitions($state),
    fn($t) => ($t['trigger'] ?? 'user') === 'coordinator'
);
$signingTurn = ($state === 'awaiting_coord_approval');
$liveSigs    = $engine->liveSignatures($wfId);

function stateBadgeClass(string $state): string
{
    if ($state === 'closed')   return 'open';
    if ($state === 'rejected') return 'closed';
    return 'pending';
}

/** A document's link. Served through document.php, never from storage/. */
function docHref(array $d): string
{
    return BASE_URL . '/document.php?id=' . (int)$d['id'];
}

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Placement file</h1>
    <p><?= $e($studentName) ?> &middot; <?= $e($p['offer_title']) ?> &middot;
       <a href="<?= BASE_URL ?>/admin/lifecycle-dashboard.php">back to the lifecycle dashboard</a></p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= $e($message) ?></div><?php endif; ?>
<?php if ($error):   ?><div class="alert alert-error"><?= $e($error) ?></div><?php endif; ?>

<!-- ===================================================================== -->
<!-- Where it stands                                                        -->
<!-- ===================================================================== -->
<div class="card">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
        <div>
            <strong style="font-size:16px;"><?= $e($p['offer_title']) ?></strong>
            <div class="offer-meta" style="margin-top:4px;">
                <?= $e($studentName) ?> &middot; <?= $e($p['matricola']) ?>
                &middot; <?= $e($p['program']) ?>
            </div>
        </div>
        <span class="badge badge-<?= stateBadgeClass($state) ?>" style="font-size:13px;">
            <?= $e($def['label']) ?>
        </span>
    </div>

    <?php if (!empty($def['description'])): ?>
        <p style="font-size:13px;color:var(--slate-light);margin-top:10px;"><?= $e($def['description']) ?></p>
    <?php endif; ?>

    <table style="margin-top:14px;font-size:13px;">
        <tr><td style="color:var(--slate-light);width:32%;">Host institution</td>
            <td><?= $e($hostName) ?>
                <?php if ($p['industry']): ?><span class="offer-meta">&middot; <?= $e($p['industry']) ?></span><?php endif; ?>
                <br><span class="offer-meta"><?= $e($p['host_email']) ?></span></td></tr>
        <tr><td style="color:var(--slate-light);">Academic tutor</td>
            <td><?= $tutorName !== null
                    ? $e($tutorName) . '<br><span class="offer-meta">' . $e($p['tutor_department'])
                      . ' &middot; ' . $e($p['tutor_email']) . '</span>'
                    : '<span style="color:#b45309;">not assigned</span>' ?></td></tr>
        <tr><td style="color:var(--slate-light);">Student contact</td>
            <td><?= $e($p['student_email']) ?></td></tr>
        <tr><td style="color:var(--slate-light);">Duration &amp; location</td>
            <td><?= (int)$p['duration_months'] ?> months &middot;
                <?= $e($p['location'] ?: 'not stated') ?>
                <?= $p['is_remote'] ? ' (remote)' : '' ?></td></tr>
        <tr><td style="color:var(--slate-light);">Academic cycle</td>
            <td><?= $e($p['cycle_name']) ?>
                <span class="offer-meta">&middot;
                    <?= $e(date('M Y', strtotime($p['cycle_start']))) ?>
                    – <?= $e(date('M Y', strtotime($p['cycle_end']))) ?></span></td></tr>
        <tr><td style="color:var(--slate-light);">Last activity</td>
            <td><?= $e(date('j M Y, H:i', strtotime($p['updated_at']))) ?></td></tr>
    </table>

    <?php /* The decision itself, on the page that shows the evidence for it. */ ?>
    <?php if ($signingTurn): ?>
        <div style="margin-top:16px;padding:14px;border-left:4px solid var(--unime-blue, #1F4E8C);
                    background:#f4f7fc;border-radius:4px;">
            <strong style="font-size:13px;">Yours is the last signature.</strong>
            <p style="font-size:13px;margin:6px 0 0;color:var(--slate);">
                The student, the supervisor and the academic tutor have all signed.
                The internship starts once you do.
            </p>
            <?php
                $sigWorkflowId = $wfId;
                $sigTransition = 'coord_approve';
                $sigPdfUrl     = $engine->agreementUrl($wfId);
                $sigLabel      = 'Sign and start the internship';
                $sigExtra      = ['action' => 'fire'];
                include '../includes/signature_pad.php';
                $sigExtra = [];
            ?>
            <form method="post" style="margin:16px 0 0;display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;"
                  onsubmit="return confirm('Send this back to the student? Every signature already on the agreement will be cleared.');">
                <input type="hidden" name="action" value="fire">
                <input type="hidden" name="workflow_id" value="<?= (int)$wfId ?>">
                <input type="hidden" name="transition" value="coord_reject">
                <input type="text" name="comment" required
                       placeholder="What the student needs to correct"
                       style="width:auto;min-width:320px;">
                <button type="submit" class="btn btn-secondary" style="width:auto;">Send back to the student</button>
            </form>
        </div>

    <?php elseif ($coordTrans): ?>
        <div style="margin-top:16px;padding:14px;border-left:4px solid var(--unime-blue, #1F4E8C);
                    background:#f4f7fc;border-radius:4px;">
            <strong style="font-size:13px;">This placement is waiting on you.</strong>
            <p style="font-size:13px;margin:6px 0 12px;color:var(--slate);">
                Read the assessments and documents below before deciding.
            </p>
            <div style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end;">
                <?php foreach ($coordTrans as $key => $t): ?>
                    <form method="post" style="margin:0;display:flex;gap:8px;align-items:flex-end;"
                          onsubmit="return confirm('<?= $e(addslashes($t['label'])) ?>?');">
                        <input type="hidden" name="action" value="fire">
                        <input type="hidden" name="workflow_id" value="<?= (int)$wfId ?>">
                        <input type="hidden" name="transition" value="<?= $e($key) ?>">
                        <?php if (needsReason($key)): ?>
                            <input type="text" name="comment" required
                                   placeholder="Reason — the student will see this"
                                   style="width:auto;min-width:300px;">
                        <?php endif; ?>
                        <button type="submit"
                                class="btn <?= needsReason($key) ? 'btn-secondary' : 'btn-primary' ?>"
                                style="width:auto;"><?= $e($t['label']) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($liveSigs): ?>
        <p style="margin-top:14px;font-size:13px;">Signed so far:
            <?php foreach (['student'=>'Student','supervisor'=>'Supervisor',
                            'tutor'=>'Academic tutor','coordinator'=>'Coordinator'] as $role => $lbl): ?>
                <?php if (isset($liveSigs[$role])): ?>
                    <span class="badge badge-open"><?= $e($lbl) ?> &#10003;</span>
                <?php endif; ?>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <?php if ($state === 'final_docs'): ?>
        <p style="margin-top:14px;font-size:13px;">Final documents:
            <?php foreach (['final_report'        => 'Student report',
                            'company_evaluation'  => 'Host evaluation',
                            'professor_assessment'=> 'Tutor assessment'] as $k => $lbl): ?>
                <span class="badge badge-<?= in_array($k, $missing, true) ? 'pending' : 'open' ?>">
                    <?= $e($lbl) ?><?= in_array($k, $missing, true) ? ' — awaited' : ' — in' ?>
                </span>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>
</div>

<!-- ===================================================================== -->
<!-- The assessments, as they were answered                                 -->
<!-- ===================================================================== -->
<div class="card">
    <details open>
        <summary style="cursor:pointer;font-size:15px;font-weight:600;">
            Assessments and reports<span class="offer-meta"> — <?= count($subs) ?></span>
        </summary>
    <p class="offer-meta" style="margin:10px 0 14px;">
        Exactly what each person submitted. Answers are shown against the
        questions they were asked, so a score cannot be read under the wrong label.
    </p>

    <?php if (!$subs): ?>
        <p class="offer-meta">Nothing submitted yet.</p>
    <?php endif; ?>

    <?php foreach ($subs as $sub):
        $form    = assessmentForm($sub['form_kind']);
        $answers = $sub['answers'];
    ?>
        <div style="border:1px solid var(--border, #e3e0d8);border-radius:8px;padding:14px 16px;margin-bottom:14px;">
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                <strong style="font-size:14px;">
                    <?= $e(LifecycleStateMachine::submissionLabel($sub['form_kind'])) ?>
                </strong>
                <span class="offer-meta">
                    <?= $e($sub['submitted_by'] ?: 'Unknown') ?>
                    &middot; <?= $e(date('j M Y, H:i', strtotime($sub['created_at']))) ?>
                    <?php if (($answers['_via'] ?? '') === 'google_form'): ?>
                        &middot; Google Form
                    <?php elseif (!empty($answers['_via'])): ?>
                        &middot; <?= $e($answers['_via']) ?>
                    <?php endif; ?>
                </span>
            </div>

            <?php if (!empty($answers['_incomplete'])): ?>
                <p style="font-size:12px;color:#b45309;margin:8px 0 0;">
                    Submitted with unanswered questions:
                    <?= $e(str_replace(',', ', ', $answers['_incomplete'])) ?>.
                </p>
            <?php endif; ?>

            <?php if ($form): ?>
                <table style="margin-top:10px;font-size:13px;">
                    <?php foreach ($form['questions'] as $q): ?>
                        <?php if ($q['type'] === 'grid'): ?>
                            <tr><td colspan="2" style="padding-top:10px;font-weight:600;">
                                <?= $e($q['label']) ?></td></tr>
                            <?php foreach ($q['rows'] as $rowKey => $rowLabel):
                                $code = assessmentScaleCode($answers[$q['id']][$rowKey] ?? ''); ?>
                                <tr>
                                    <td style="color:var(--slate-light);padding-left:14px;width:52%;">
                                        <?= $e($rowLabel) ?></td>
                                    <td><?= $code === '' ? '—'
                                            : $e($code . ' — ' . assessmentScale()[$code]) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td style="color:var(--slate-light);width:52%;vertical-align:top;">
                                    <?= $e($q['label']) ?></td>
                                <td><?= nl2br($e(assessmentReadable($q, $answers[$q['id']] ?? ''))) ?></td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </table>
            <?php else: ?>
                <!-- No definition for this kind — the student's uploaded report is
                     the usual case. Show the document instead of empty rows. -->
                <p style="font-size:13px;margin:10px 0 0;color:var(--slate);">
                    Submitted as a file. It is listed under Documents below.
                </p>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </details>
</div>

<!-- ===================================================================== -->
<!-- Documents, superseded drafts included                                  -->
<!-- ===================================================================== -->
<div class="card">
    <details>
        <summary style="cursor:pointer;font-size:15px;font-weight:600;">
            Documents<span class="offer-meta"> — <?= count($docs) ?></span>
        </summary>
    <p class="offer-meta" style="margin:10px 0 12px;">
        Superseded versions are kept. The agreement is re-rendered on every
        signature, so each round of approval leaves one behind.
    </p>

    <?php if (!$docs): ?>
        <p class="offer-meta">No documents generated yet.</p>
    <?php else: ?>
        <table style="font-size:13px;">
            <tr><th>Document</th><th>Format</th><th>Created</th><th>Status</th><th></th></tr>
            <?php foreach ($docs as $d): $live = empty($d['superseded_at']); ?>
                <tr<?= $live ? '' : ' style="opacity:.6;"' ?>>
                    <td><?= $e(ucfirst(str_replace('_', ' ', $d['doc_type']))) ?></td>
                    <td><?= $e(strtoupper($d['format'])) ?></td>
                    <td><?= $e(date('j M Y, H:i', strtotime($d['created_at']))) ?></td>
                    <td><?= $live
                            ? '<span class="badge badge-open">current</span>'
                            : '<span class="badge badge-closed">superseded '
                              . $e(date('j M', strtotime($d['superseded_at']))) . '</span>' ?></td>
                    <td><a class="btn btn-secondary" style="width:auto;" target="_blank"
                           href="<?= docHref($d) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
    </details>
</div>

<!-- ===================================================================== -->
<!-- Signatures, voided ones included                                       -->
<!-- ===================================================================== -->
<div class="card">
    <details>
        <summary style="cursor:pointer;font-size:15px;font-weight:600;">
            Signatures<span class="offer-meta"> — <?= count($sigs) ?></span>
        </summary>
    <p class="offer-meta" style="margin:10px 0 12px;">
        A signature is voided when the placement goes back for revision — the
        document changed, so the approvals of the old one no longer hold.
    </p>

    <?php if (!$sigs): ?>
        <p class="offer-meta">Nobody has signed yet.</p>
    <?php else: ?>
        <table style="font-size:13px;">
            <tr><th>Role</th><th>Signed by</th><th>When</th><th>Status</th></tr>
            <?php foreach ($sigs as $sig): $live = empty($sig['voided_at']); ?>
                <tr<?= $live ? '' : ' style="opacity:.6;"' ?>>
                    <td><?= $e(ucfirst($sig['role'])) ?></td>
                    <td><?= $e($sig['signer_name'] ?: ($sig['user_name'] ?: 'Unknown')) ?></td>
                    <td><?= $e(date('j M Y, H:i', strtotime($sig['signed_at']))) ?></td>
                    <td><?= $live
                            ? '<span class="badge badge-open">stands</span>'
                            : '<span class="badge badge-closed">voided '
                              . $e(date('j M', strtotime($sig['voided_at']))) . '</span>' ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
    </details>
</div>

<!-- ===================================================================== -->
<!-- The complete history                                                   -->
<!-- ===================================================================== -->
<div class="card">
    <details>
        <summary style="cursor:pointer;font-size:15px;font-weight:600;">
            History<span class="offer-meta"> — <?= count($hist) ?> steps</span>
        </summary>
    <p class="offer-meta" style="margin:10px 0 12px;">
        Every transition this placement has made, including the ones that sent
        it backwards.
    </p>

    <?php if (!$hist): ?>
        <p class="offer-meta">No transitions recorded.</p>
    <?php else: ?>
        <table style="font-size:13px;">
            <tr><th>When</th><th>From</th><th>To</th><th>By</th><th>Reason given</th></tr>
            <?php foreach (array_reverse($hist) as $h):
                $fromDef = $engine->stateDef($h['from_state']);
                $toDef   = $engine->stateDef($h['to_state']); ?>
                <tr>
                    <td style="white-space:nowrap;"><?= $e(date('j M Y, H:i', strtotime($h['created_at']))) ?></td>
                    <td><?= $e($fromDef['label'] ?? $h['from_state']) ?></td>
                    <td><strong><?= $e($toDef['label'] ?? $h['to_state']) ?></strong></td>
                    <td><?= $e($h['triggered_by_name']
                                 ?: ucfirst((string)($h['trigger_source'] ?? 'system'))) ?></td>
                    <td><?= $h['comment'] !== null && $h['comment'] !== ''
                            ? nl2br($e($h['comment'])) : '<span class="offer-meta">—</span>' ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
    </details>
</div>

<!-- ===================================================================== -->
<!-- The detail behind the summary                                          -->
<!-- ===================================================================== -->
<div class="card">
    <details>
        <summary style="cursor:pointer;font-size:15px;font-weight:600;">Student and offer detail</summary>

        <h3 style="font-size:13px;margin:14px 0 6px;">Student</h3>
        <table style="font-size:13px;">
            <tr><td style="color:var(--slate-light);width:32%;">Matricola</td><td><?= $e($p['matricola']) ?></td></tr>
            <tr><td style="color:var(--slate-light);">Programme</td><td><?= $e($p['program']) ?></td></tr>
            <tr><td style="color:var(--slate-light);">Enrolled</td><td><?= $e($p['enrollment_year']) ?></td></tr>
            <tr><td style="color:var(--slate-light);">CFU</td><td><?= (int)$p['total_cfu'] ?></td></tr>
            <tr><td style="color:var(--slate-light);">GPA</td>
                <td><?= $p['gpa'] !== null ? $e($p['gpa']) : '—' ?></td></tr>
        </table>

        <h3 style="font-size:13px;margin:18px 0 6px;">Offer</h3>
        <table style="font-size:13px;">
            <tr><td style="color:var(--slate-light);width:32%;">Type</td><td><?= $e(ucfirst($p['offer_type'])) ?></td></tr>
            <tr><td style="color:var(--slate-light);">Domain</td><td><?= $e($p['domain'] ?: '—') ?></td></tr>
            <tr><td style="color:var(--slate-light);">Starts</td>
                <td><?= $p['offer_start'] ? $e(date('j M Y', strtotime($p['offer_start']))) : '—' ?></td></tr>
            <tr><td style="color:var(--slate-light);">Allocated</td>
                <td><?= $e(date('j M Y', strtotime($p['allocated_at']))) ?></td></tr>
        </table>
        <p style="font-size:13px;margin-top:10px;color:var(--slate);">
            <?= nl2br($e($p['offer_description'])) ?></p>

        <h3 style="font-size:13px;margin:18px 0 6px;">Correlation token</h3>
        <p class="offer-meta" style="margin:0 0 6px;">
            What the assessment links carry. Anyone holding it can submit an
            assessment for this placement, so treat it as a password.
        </p>
        <code style="font-size:12px;word-break:break-all;"><?= $e($p['correlation_token']) ?></code>
    </details>
</div>

<?php require '../includes/footer.php'; ?>
