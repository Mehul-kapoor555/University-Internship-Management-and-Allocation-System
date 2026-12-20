<?php
/**
 * professor/supervised.php — the academic tutor's view of their tutees.
 *
 * The buttons on a card are the transitions of its current state whose trigger
 * is 'professor', read straight from the FSM definition. A professor only ever
 * sees placements they actually tutor, and every POST re-checks that.
 *
 * What a tutor needs in order to act, and now has here:
 *   - the agreement they are being asked to approve, as a link
 *   - a reason box, because requesting a revision without one tells the
 *     student nothing
 *   - their own assessment form while the placement is collecting final
 *     documents, and the state of the other two
 *   - the history of the placement, so an approval is not made blind
 */
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/webhook_config.php';
require '../includes/LifecycleStateMachine.php';
requireRole(['professor']);

$me = currentUser();
$activePage = 'supervised';
$engine = new LifecycleStateMachine($db);
// Outcome of the last POST, stashed by the redirect below.
$flash = $_SESSION['lifecycle_flash'] ?? null;
unset($_SESSION['lifecycle_flash']);
$message = $flash['message'] ?? '';
$error   = $flash['error'] ?? '';

// This professor's professors.id
$prof = $db->prepare("SELECT id FROM professors WHERE user_id = ?");
$prof->execute([$me['id']]);
$profRow = $prof->fetch();
$profId = $profRow['id'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $profId) {
    $wfId  = (int)($_POST['workflow_id'] ?? 0);
    $trans = $_POST['transition'] ?? '';
    $comment = trim($_POST['comment'] ?? '') ?: null;
    $sig   = $_POST['signature'] ?? '';

    // Ownership check: the workflow must belong to a placement this professor tutors.
    $own = $db->prepare("
        SELECT w.id FROM workflow_states w
        JOIN supervisor_assignments sa ON sa.allocation_id = w.allocation_id
        WHERE w.id = ? AND sa.professor_id = ?
    ");
    $own->execute([$wfId, $profId]);
    if (!$own->fetch()) {
        $error = 'You are not the academic tutor for that placement.';
    } elseif ($trans === 'tutor_approve') {
        $res = $engine->approveWithSignature(
            $wfId, $trans, (int)$me['id'],
            $me['name'], $sig, $comment
        );
        $message = $res['ok'] ? 'Signed. The agreement has gone to the coordinator.' : '';
        $error   = $res['ok'] ? '' : $res['reason'];
    } else {
        $res = $engine->fire($wfId, $trans, 'user', (int)$me['id'], $comment);
        if ($res['ok']) {
            $def = $engine->stateDef($res['new_state']);
            $message = 'Done. The placement is now: ' . ($def['label'] ?? $res['new_state']) . '.';
        } else {
            $error = $res['reason'];
        }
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
if ($profId) {
    $stmt = $db->prepare("
        SELECT w.id AS workflow_id, w.current_state, w.correlation_token,
               o.title AS offer_title,
               CONCAT(pu.first_name,' ',pu.last_name) AS poster_name,
               CONCAT(su.first_name,' ',su.last_name) AS student_name,
               s.matricola,
               c.name AS cycle_name
        FROM workflow_states w
        JOIN supervisor_assignments sa ON sa.allocation_id = w.allocation_id
        JOIN allocations a       ON a.id = w.allocation_id
        JOIN matching_rounds r   ON r.id = a.round_id
        JOIN academic_cycles c   ON c.id = r.cycle_id
        JOIN internship_offers o ON o.id = a.offer_id
        JOIN users pu            ON pu.id = o.posted_by_user_id
        JOIN students s          ON s.id = a.student_id
        JOIN users su            ON su.id = s.user_id
        WHERE sa.professor_id = ?
        ORDER BY w.id DESC
    ");
    $stmt->execute([$profId]);
    $placements = $stmt->fetchAll();
}

/** A transition that sends work back deserves a reason. */
function needsReason(string $key): bool
{
    return str_contains($key, 'reject');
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
    <h1>My tutees</h1>
    <p>Placements where you are the academic tutor, and their point in the internship lifecycle.</p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if (empty($placements)): ?>
    <div class="card empty-state"><p>You are not the academic tutor for any placement yet.</p></div>
<?php else: ?>
    <?php foreach ($placements as $p): ?>
        <?php
            $state = $p['current_state'];
            $def   = $engine->stateDef($state);
            $label = $def['label'] ?? $state;
            $wfId  = (int)$p['workflow_id'];

            $profTrans = array_filter(
                $engine->availableTransitions($state),
                fn($t) => ($t['trigger'] ?? 'user') === 'professor'
            );

            $missing = $state === 'final_docs' ? $engine->finalJoinMissing($wfId) : [];
            $owesAssessment = in_array('professor_assessment', $missing, true);

            $docRows = $engine->documents($wfId);
            $sigs    = $engine->liveSignatures($wfId);
            $myTurn  = ($state === 'awaiting_tutor_approval');
        ?>
        <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
                <div>
                    <strong><?= htmlspecialchars($p['offer_title']) ?></strong>
                    <div class="offer-meta">
                        <?= htmlspecialchars($p['student_name']) ?> · <?= htmlspecialchars($p['matricola']) ?>
                        · Host: <?= htmlspecialchars($p['poster_name']) ?>
                        · <?= htmlspecialchars($p['cycle_name']) ?>
                    </div>
                </div>
                <span class="badge badge-<?= stateBadgeClass($state) ?>"><?= htmlspecialchars($label) ?></span>
            </div>

            <?php if (!empty($def['description'])): ?>
                <p style="font-size:13px;color:var(--slate-light);margin-top:10px;"><?= htmlspecialchars($def['description']) ?></p>
            <?php endif; ?>

            <?php if ($docRows): ?>
                <div style="margin-top:12px;font-size:13px;">
                    <strong>Documents</strong>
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

            <?php if ($state === 'final_docs'): ?>
                <div style="margin-top:12px;font-size:13px;">
                    Final documents:
                    <?php foreach (['final_report'=>'Student report','company_evaluation'=>'Host evaluation','professor_assessment'=>'Your assessment'] as $k => $lbl): ?>
                        <span class="badge badge-<?= in_array($k, $missing, true) ? 'pending' : 'open' ?>">
                            <?= $lbl ?><?= in_array($k, $missing, true) ? '' : ' ✓' ?>
                        </span>
                    <?php endforeach; ?>
                    <p style="margin-top:8px;color:var(--slate-light);">
                        The placement moves on only once all three are in — whichever arrives last releases it.
                    </p>
                    <?php if ($owesAssessment): ?>
                        <a class="btn btn-primary" style="width:auto;margin-top:4px;" target="_blank"
                           href="<?= htmlspecialchars(assessmentFormLink('professor_assessment', $p['correlation_token'], ['student' => $p['student_name'] ?? '', 'placement' => $p['offer_title'] ?? ''])) ?>">
                            Submit your assessment
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($sigs): ?>
                <div style="margin-top:10px;font-size:13px;">
                    Signed so far:
                    <?php foreach (['student'=>'Student','supervisor'=>'Supervisor','tutor'=>'You','coordinator'=>'Coordinator'] as $role => $lbl): ?>
                        <?php if (isset($sigs[$role])): ?>
                            <span class="badge badge-open"><?= $lbl ?> ✓</span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($myTurn): ?>
                <p style="font-size:13px;margin-top:12px;"><strong>Read the agreement above, then sign it.</strong>
                   The parties before you have already signed. Yours continues the approval.</p>
                <?php
                    $sigWorkflowId = $wfId;
                    $sigTransition = 'tutor_approve';
                    $sigPdfUrl     = $engine->agreementUrl($wfId);
                    $sigLabel      = 'Sign and send';
                    include '../includes/signature_pad.php';
                ?>
                <form method="post" style="margin:16px 0 0;display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;"
                      onsubmit="return confirm('Send this back to the student? Every signature already on the agreement will be cleared.');">
                    <input type="hidden" name="workflow_id" value="<?= $wfId ?>">
                    <input type="hidden" name="transition" value="tutor_reject">
                    <input type="text" name="comment" required
                           placeholder="What the student needs to correct"
                           style="width:auto;min-width:320px;">
                    <button type="submit" class="btn btn-secondary" style="width:auto;">Send back to the student</button>
                </form>
            <?php elseif (!empty($profTrans)): ?>
                <div style="margin-top:14px;display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end;">
                    <?php foreach ($profTrans as $key => $t): ?>
                        <form method="post" style="margin:0;display:flex;gap:8px;align-items:flex-end;"
                              onsubmit="return confirm('<?= htmlspecialchars(addslashes($t['label'])) ?>?');">
                            <input type="hidden" name="workflow_id" value="<?= $wfId ?>">
                            <input type="hidden" name="transition" value="<?= htmlspecialchars($key) ?>">
                            <?php if (needsReason($key)): ?>
                                <input type="text" name="comment" required
                                       placeholder="What needs changing — the student will see this"
                                       style="width:auto;min-width:300px;">
                            <?php endif; ?>
                            <button type="submit" class="btn btn-secondary" style="width:auto;"><?= htmlspecialchars($t['label']) ?></button>
                        </form>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($state !== 'final_docs'): ?>
                <p class="offer-meta" style="margin-top:10px;">No action needed from you at this stage.</p>
            <?php endif; ?>

            <?php
                // Only this person's part of the document's life. The states
                // the placement passed through, and who else touched it, are
                // deliberately not here: an approver judges the document in
                // front of them, they do not track its journey.
                $mine = $engine->personalHistory($wfId, (int)$me['id'], 'awaiting_tutor_approval');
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
