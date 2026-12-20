<?php
/**
 * professor/hosted.php — placements running on offers this professor posted.
 *
 * This is the SUPERVISOR role, not the academic tutor role. The supervisor is
 * whoever posted the offer and runs the internship day to day; the academic
 * tutor is the university professor overseeing it, and a professor is never
 * the tutor for a student on their own offer. "My tutees" is the other page.
 *
 * The supervisor is second in the approval chain: the student signs, then the
 * supervisor, then the tutor, then the coordinator. Approving means drawing a
 * signature, which is stamped onto the agreement and carried to the next
 * person. Sending it back goes to the STUDENT, never to the previous approver.
 *
 * company/hosted.php is this file with one line changed (the role check).
 */
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/webhook_config.php';
require '../includes/LifecycleStateMachine.php';
requireRole(['professor']);

$me = currentUser();
$activePage = 'hosted';
$engine = new LifecycleStateMachine($db);
// Outcome of the last POST, stashed by the redirect below.
$flash = $_SESSION['lifecycle_flash'] ?? null;
unset($_SESSION['lifecycle_flash']);
$message = $flash['message'] ?? '';
$error   = $flash['error'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $wfId    = (int)($_POST['workflow_id'] ?? 0);
    $trans   = $_POST['transition'] ?? '';
    $comment = trim($_POST['comment'] ?? '') ?: null;
    $sig     = $_POST['signature'] ?? '';

    // Ownership: the placement must sit on an offer this user posted.
    $own = $db->prepare("
        SELECT w.id FROM workflow_states w
        JOIN allocations a       ON a.id = w.allocation_id
        JOIN internship_offers o ON o.id = a.offer_id
        WHERE w.id = ? AND o.posted_by_user_id = ?
    ");
    $own->execute([$wfId, $me['id']]);

    if (!$own->fetch()) {
        $error = 'You are not hosting that placement.';
    } elseif ($trans === 'supervisor_approve') {
        $res = $engine->approveWithSignature(
            $wfId, $trans, (int)$me['id'],
            $me['name'], $sig, $comment
        );
        $message = $res['ok'] ? 'Signed. The agreement has gone to the academic tutor.' : '';
        $error   = $res['ok'] ? '' : $res['reason'];
    } else {
        $res = $engine->fire($wfId, $trans, 'user', (int)$me['id'], $comment);
        $message = $res['ok'] ? 'Sent back to the student. All signatures on the agreement have been cleared.' : '';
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

$stmt = $db->prepare("
    SELECT w.id AS workflow_id, w.current_state, w.correlation_token,
           o.title AS offer_title,
           CONCAT(su.first_name,' ',su.last_name) AS student_name,
           s.matricola,
           CONCAT(tu.first_name,' ',tu.last_name) AS tutor_name,
           c.name AS cycle_name
    FROM workflow_states w
    JOIN allocations a       ON a.id = w.allocation_id
    JOIN matching_rounds r   ON r.id = a.round_id
    JOIN academic_cycles c   ON c.id = r.cycle_id
    JOIN internship_offers o ON o.id = a.offer_id
    JOIN students s          ON s.id = a.student_id
    JOIN users su            ON su.id = s.user_id
    LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
    LEFT JOIN professors prof ON prof.id = sa.professor_id
    LEFT JOIN users tu        ON tu.id = prof.user_id
    WHERE o.posted_by_user_id = ?
    ORDER BY w.id DESC
");
$stmt->execute([$me['id']]);
$placements = $stmt->fetchAll();

function stateBadgeClass(string $state): string
{
    if ($state === 'closed')   return 'open';
    if ($state === 'rejected') return 'closed';
    return 'pending';
}

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Placements I host</h1>
    <p>Students placed on offers you posted. You are their supervisor, and second in the approval chain.</p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if (empty($placements)): ?>
    <div class="card empty-state"><p>No student has been placed on one of your offers yet.</p></div>
<?php else: ?>
    <?php foreach ($placements as $p): ?>
        <?php
            $state = $p['current_state'];
            $def   = $engine->stateDef($state);
            $wfId  = (int)$p['workflow_id'];
            $myTurn = ($state === 'awaiting_supervisor_approval');

            $docs = $engine->documents($wfId);
            $sigs = $engine->liveSignatures($wfId);

            $missing = $state === 'final_docs' ? $engine->finalJoinMissing($wfId) : [];
            $owesEvaluation = in_array('company_evaluation', $missing, true);
        ?>
        <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
                <div>
                    <strong><?= htmlspecialchars($p['offer_title']) ?></strong>
                    <div class="offer-meta">
                        <?= htmlspecialchars($p['student_name']) ?> · <?= htmlspecialchars($p['matricola']) ?>
                        · Academic tutor: <?= $p['tutor_name'] !== null ? htmlspecialchars($p['tutor_name']) : 'not assigned' ?>
                        · <?= htmlspecialchars($p['cycle_name']) ?>
                    </div>
                </div>
                <span class="badge badge-<?= stateBadgeClass($state) ?>"><?= htmlspecialchars($def['label'] ?? $state) ?></span>
            </div>

            <?php if (!empty($def['description'])): ?>
                <p style="font-size:13px;color:var(--slate-light);margin-top:10px;"><?= htmlspecialchars($def['description']) ?></p>
            <?php endif; ?>

            <?php if ($sigs): ?>
                <div style="margin-top:10px;font-size:13px;">
                    Signed so far:
                    <?php foreach (['student'=>'Student','supervisor'=>'You','tutor'=>'Tutor','coordinator'=>'Coordinator'] as $role => $lbl): ?>
                        <?php if (isset($sigs[$role])): ?>
                            <span class="badge badge-open"><?= $lbl ?> ✓</span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($docs): ?>
                <div style="margin-top:12px;font-size:13px;">
                    <strong>Documents</strong>
                    <div style="margin-top:6px;display:flex;gap:8px;flex-wrap:wrap;">
                        <?php foreach ($docs as $d): ?>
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
                      below only appear while the placement is collecting final
                      documents, which left an assessment submitted at any other
                      moment with nothing to show for it. */ ?>
            <?php $subs = $engine->submissions($wfId); if ($subs): ?>
                <div style="margin-top:12px;font-size:13px;">
                    <strong>Received</strong>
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

            <?php if ($myTurn): ?>
                <p style="font-size:13px;margin-top:12px;"><strong>Read the agreement above, then sign it.</strong>
                   Your signature is added to the document and it continues through approval.</p>
                <?php
                    $sigWorkflowId = $wfId;
                    $sigTransition = 'supervisor_approve';
                    $sigPdfUrl     = $engine->agreementUrl($wfId);
                    $sigLabel      = 'Sign and send';
                    include '../includes/signature_pad.php';
                ?>
                <form method="post" style="margin:16px 0 0;display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;"
                      onsubmit="return confirm('Send this back to the student? Every signature already on the agreement will be cleared.');">
                    <input type="hidden" name="workflow_id" value="<?= $wfId ?>">
                    <input type="hidden" name="transition" value="supervisor_reject">
                    <input type="text" name="comment" required
                           placeholder="What the student needs to correct"
                           style="width:auto;min-width:320px;">
                    <button type="submit" class="btn btn-secondary" style="width:auto;">Send back to the student</button>
                </form>
            <?php endif; ?>

            <?php if ($state === 'final_docs' && $owesEvaluation): ?>
                <?php $evalLink = assessmentFormLinkAbsolute('company_evaluation', $p['correlation_token'], ['student' => $p['student_name'] ?? '', 'placement' => $p['offer_title'] ?? '']); ?>
                <div style="margin-top:12px;font-size:13px;padding:14px;border:1px solid var(--border-strong,#94a3b8);border-radius:8px;">
                    <strong>Your evaluation is needed to close this internship.</strong>
                    <div style="margin-top:8px;">
                        <a class="btn btn-primary" style="width:auto;" target="_blank"
                           href="<?= htmlspecialchars($evalLink) ?>">
                            Open the evaluation form
                        </a>
                    </div>
                    <!--
                        This is the whole reason the evaluation is a form rather
                        than a page: the person who actually supervised the
                        student day to day is often not the account holder
                        reading this, and will never have a university login.
                        The link carries the placement with it, so it can simply
                        be passed on.
                    -->
                    <p style="margin:12px 0 4px;color:var(--slate-light);">
                        Somebody else supervised the student day to day? Send them this link —
                        they do not need an account.
                    </p>
                    <input type="text" readonly value="<?= htmlspecialchars($evalLink) ?>"
                           onclick="this.select();"
                           style="width:100%;font-size:12px;font-family:monospace;">
                </div>
            <?php endif; ?>

            <?php if (!$myTurn && $state !== 'final_docs'): ?>
                <p class="offer-meta" style="margin-top:10px;">Nothing needed from you at this stage.</p>
            <?php endif; ?>

            <?php
                // Only this person's part of the document's life. The states
                // the placement passed through, and who else touched it, are
                // deliberately not here: an approver judges the document in
                // front of them, they do not track its journey.
                $mine = $engine->personalHistory($wfId, (int)$me['id'], 'awaiting_supervisor_approval');
            ?>
            <details style="margin-top:14px;">
                <summary style="cursor:pointer;font-size:13px;color:var(--slate);">Your part in this</summary>
                <?php if ($mine): ?>
                    <table style="margin-top:10px;">
                        <thead><tr><th>What happened</th><th>Note</th><th>When</th></tr></thead>
                        <tbody>
                        <?php foreach ($mine as $m): ?>
                            <tr>
                                <td><?= htmlspecialchars($m['what']) ?></td>
                                <td class="offer-meta"><?= htmlspecialchars($m['comment'] ?? '—') ?></td>
                                <td class="offer-meta"><?= htmlspecialchars(date('d M H:i', strtotime($m['when']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p class="offer-meta" style="margin-top:8px;">This document has not reached you yet.</p>
                <?php endif; ?>
            </details>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require '../includes/footer.php'; ?>
