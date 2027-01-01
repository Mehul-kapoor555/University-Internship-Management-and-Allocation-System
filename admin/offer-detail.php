<?php
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/engine_runner.php';
requireRole(['coordinator']);

$me = currentUser();
$activePage = 'offers-review';
$error = '';

/**
 * Full review page for a single offer.
 *
 * The approve/reject decision lives here rather than on the queue, so the
 * coordinator has read the whole description, the eligibility rules, the
 * deadline and the required skills before publishing anything to the student
 * body. Either decision notifies the poster: previously an offer could be
 * approved or rejected and the professor or company was never told, so they
 * had no way to know their submission had been handled.
 */

$offerId = (int)($_GET['id'] ?? 0);
if ($offerId <= 0) {
    header('Location: ' . BASE_URL . '/admin/offer-reviews.php');
    exit;
}

// ---------------------------------------------------------------- decision --
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $reason = trim($_POST['reason'] ?? '');

    $stmt = $db->prepare("
        SELECT o.id, o.title, o.status, o.posted_by_user_id, u.role AS poster_role
        FROM internship_offers o
        JOIN users u ON u.id = o.posted_by_user_id
        WHERE o.id = ?
    ");
    $stmt->execute([$offerId]);
    $target = $stmt->fetch();

    if (!$target) {
        $error = 'That offer no longer exists.';
    } elseif (!in_array($action, ['approve', 'reject', 'golive'], true)) {
        $error = 'Unknown action.';
    } elseif (in_array($action, ['approve', 'reject'], true)
              && $target['status'] === 'open'
              && cycleState($db) !== 'APPLICATIONS_OPEN') {
        // A live offer in a cycle past its application window has already been
        // applied to, ranked, and in all likelihood matched on. Rejecting it at
        // that point would pull an offer out from under students who chose it,
        // and approving it again would mean nothing. Checked here as well as
        // hidden in the page, because a tab left open still has the buttons.
        $error = 'This offer is live and applications have closed. Students have '
               . 'already applied to it, so it cannot be approved or rejected now.';
    } elseif ($action === 'reject' && $reason === '') {
        $error = 'A rejection needs a reason. The poster has to know what to fix.';
    } elseif ($action === 'golive' && $target['status'] !== 'approved') {
        // Checked on the server as well as hidden in the page. The button is only
        // rendered for an approved offer, but a stale tab or a hand-made POST can
        // still arrive, and publishing a rejected offer is not a small mistake.
        $error = 'Only an approved offer can be published. This one is '
               . $target['status'] . '.';
    } elseif ($action === 'golive' && cycleState($db) !== 'APPLICATIONS_OPEN') {
        // A5: an offer admitted after the close would sit in a cycle nobody could
        // apply to it in, and would still be counted by the integrity checks and
        // the unclaimed-capacity report. It waits for the next window instead.
        $error = 'An offer can only be published while applications are open.';
    } elseif ($action === 'golive' && activeCycleId($db) === null) {
        $error = 'There is no active cycle to admit this offer to.';
    } else {
        // Read before the transaction opens, so the guard above and the write
        // below cannot disagree about which cycle this is.
        $goLiveCycleId = $action === 'golive' ? activeCycleId($db) : null;

        try {
            $db->beginTransaction();

            // A7. Approving and publishing are two separate steps.
            //
            // 'approved' means the coordinator has read the offer and is happy with
            // it. Students still cannot see it. 'open' is what makes it visible, and
            // the Go live button is the only thing in the project that writes it.
            //
            // ('archived' was the old word for 'rejected'. Migration 022 renamed the
            // value, so writing the old one now fails outright under strict mode
            // with "Data truncated for column 'status'".)
            $newStatus = [
                'approve' => 'approved',
                'reject'  => 'rejected',
                'golive'  => 'open',
            ][$action];

            // The reason is stored on the offer, not only sent in the notification.
            // A poster can clear a notification; the review queue still has to be
            // able to say why an offer was turned down. Approving clears it, so a
            // re-approved offer does not keep an explanation that no longer applies.
            $db->prepare("UPDATE internship_offers SET status = ?, rejection_reason = ? WHERE id = ?")
               ->execute([$newStatus, $action === 'reject' ? $reason : null, $offerId]);

            // A5. An offer published during the application window joins the cycle
            // there and then. The batch at open_applications caught everything that
            // was already open; this catches the ones published afterwards.
            //
            // Together with the APPLICATIONS_OPEN guard above, this is what makes
            // "every offer that is ever open during a cycle has a cycle_offers row"
            // true by construction rather than by luck - which is why no query
            // anywhere needs to join the two tables to filter correctly.
            if ($action === 'golive') {
                $db->prepare("INSERT IGNORE INTO cycle_offers (cycle_id, offer_id) VALUES (?, ?)")
                   ->execute([$goLiveCycleId, $offerId]);
            }

            // Send the poster back to their own offers list, which differs by role.
            $posterLink = $target['poster_role'] === 'company'
                ? BASE_URL . '/company/my-offers.php'
                : BASE_URL . '/professor/my-offers.php';

            // The history line goes inside the same transaction as the status
            // change, so the record and the thing it records either both happen
            // or neither does. A rejection whose reason was not written down is
            // worse than no rejection at all.
            logOfferEvent(
                $db,
                $offerId,
                $action === 'golive' ? 'went_live' : ($action === 'approve' ? 'approved' : 'rejected'),
                (int)$user['id'],
                $action === 'reject' ? $reason : ($reason !== '' ? $reason : null)
            );

            if ($action === 'approve') {
                notify(
                    $db, (int)$target['posted_by_user_id'],
                    'Offer approved',
                    'Your offer "' . $target['title'] . '" has been approved. It is not visible to '
                        . 'students yet - the coordinator publishes it once applications are open.'
                        . ($reason !== '' ? ' Coordinator note: ' . $reason : ''),
                    'success',
                    $posterLink
                );
            } elseif ($action === 'golive') {
                notify(
                    $db, (int)$target['posted_by_user_id'],
                    'Offer published',
                    'Your offer "' . $target['title'] . '" is now live. Students can see it and '
                        . 'apply while applications are open.',
                    'success',
                    $posterLink
                );
            } else {
                notify(
                    $db, (int)$target['posted_by_user_id'],
                    'Offer not approved',
                    'Your offer "' . $target['title'] . '" was not approved. Reason: ' . $reason,
                    'warning',
                    $posterLink
                );
            }

            $db->commit();

            // A8. The cohort rescore runs AFTER the commit, never inside it.
            //
            // The engine is a separate Python process with its own connection, so
            // it cannot see rows this transaction has not committed - it would read
            // the offer as still 'approved' and write nothing for it. And it takes
            // roughly 25 seconds, which is far too long to hold a write transaction
            // open on internship_offers while every other page waits behind it.
            //
            // engine_runner.php already raises the PHP time limit to 600 seconds
            // per call, so nothing extra is needed here for the wait itself.
            //
            // If the rescore fails the offer stays live and the coordinator is told
            // plainly. That is the right way round: the offer really is published,
            // and the scores are rebuilt by the next close of applications anyway.
            if ($action === 'golive') {
                $ids = $db->query(
                    "SELECT s.id
                       FROM students s
                       JOIN users u ON u.id = s.user_id
                      WHERE u.is_active = 1
                      ORDER BY s.id"
                )->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($ids)) {
                    // One process for the whole cohort, not one per student. The
                    // model loads once instead of thirty times - the same reason
                    // auto_ranking.php batches its close-of-applications pass.
                    $res = EngineRunner::run('recommendation',
                                             ['student-ids' => implode(',', $ids)]);
                    if (!$res['success']) {
                        header('Location: ' . BASE_URL
                             . '/admin/offer-reviews.php?live=1&rescore=failed');
                        exit;
                    }
                }
            }

            $flag = [
                'approve' => 'approved',
                'reject'  => 'rejected',
                'golive'  => 'live',
            ][$action];
            header('Location: ' . BASE_URL . '/admin/offer-reviews.php?' . $flag . '=1');
            exit;

        } catch (Throwable $e) {
            $db->rollBack();
            $error = 'Could not record the decision: ' . $e->getMessage();
        }
    }
}

// ------------------------------------------------------------------- load ---
$stmt = $db->prepare("
    SELECT o.*,
           u.first_name, u.last_name, u.email AS poster_email, u.role AS poster_role,
           c.company_name, c.industry, c.website,
           p.department
    FROM internship_offers o
    JOIN users u ON u.id = o.posted_by_user_id
    LEFT JOIN companies  c ON c.user_id = u.id
    LEFT JOIN professors p ON p.user_id = u.id
    WHERE o.id = ?
");
$stmt->execute([$offerId]);
$offer = $stmt->fetch();

if (!$offer) {
    $activePage = 'offers-review';
    require '../includes/header.php';
    echo '<div class="alert alert-error">That offer does not exist.</div>';
    echo '<p><a href="' . BASE_URL . '/admin/offer-reviews.php">← Back to review queue</a></p>';
    require '../includes/footer.php';
    exit;
}

$stmt = $db->prepare("
    SELECT s.name, os.importance, os.minimum_proficiency
    FROM offer_skills os
    JOIN skills s ON s.id = os.skill_id
    WHERE os.offer_id = ?
    ORDER BY os.importance ASC, s.name ASC
");
$stmt->execute([$offerId]);
$skills = $stmt->fetchAll();

$posterName = $offer['company_name'] ?: trim($offer['first_name'] . ' ' . $offer['last_name']);
$isPending  = $offer['status'] === 'draft';

/*
 * How each status reads on screen. The same five words as offer-reviews.php.
 *
 * This used to be written inline as "open means Approved, anything else means
 * Rejected", which was already wrong for a closed offer -- one that simply
 * filled up was shown to the coordinator as though it had been turned down.
 * With 'approved' and 'rejected' both real values now, a map is the only
 * version that stays honest.
 *
 * 'approved' and 'open' now mean different things. 'approved' is the
 * coordinator's yes and nothing more - students cannot see the offer. 'open' is
 * what makes it visible, and only the Go live button writes it. That is why
 * 'approved' reads "not yet live" rather than just "Approved".
 */
$STATUS_LABEL = [
    'draft'    => 'Awaiting review',
    'approved' => 'Approved · not yet live',
    'open'     => 'Live',
    'closed'   => 'Closed',
    'rejected' => 'Rejected',
];
$STATUS_BADGE = [
    'draft'    => 'badge-pending',
    'approved' => 'badge-pending',
    'open'     => 'badge-open',
    'closed'   => 'badge-closed',
    'rejected' => 'badge-rejected',
];
$statusLabel = $STATUS_LABEL[$offer['status']] ?? $offer['status'];
$statusBadge = $STATUS_BADGE[$offer['status']] ?? 'badge-pending';

// Read once - the go-live panel below asks about it twice.
$cycleNow = cycleState($db);

require '../includes/header.php';
?>

<div class="page-header">
    <h1><?= htmlspecialchars($offer['title']) ?></h1>
    <p>
        <span class="protocol">OFF-<?= str_pad($offer['id'], 4, '0', STR_PAD_LEFT) ?></span>
        · <?= htmlspecialchars(ucfirst($offer['type'])) ?> placement
        · <span class="badge <?= $statusBadge ?>"><?= htmlspecialchars($statusLabel) ?></span>
    </p>
</div>

<p><a href="<?= BASE_URL ?>/admin/offer-reviews.php">← Back to review queue</a></p>

<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<div class="card">
    <h3>Description</h3>
    <p style="white-space:pre-wrap;margin-top:8px;"><?= htmlspecialchars($offer['description']) ?></p>
</div>

<div class="card">
    <h3>Placement terms</h3>
    <div class="field-row"><span>Domain</span><span><?= htmlspecialchars($offer['domain'] ?: '—') ?></span></div>
    <div class="field-row"><span>Capacity</span><span><?= (int)$offer['capacity'] ?> student<?= (int)$offer['capacity'] === 1 ? '' : 's' ?></span></div>
    <div class="field-row"><span>Duration</span><span><?= (int)$offer['duration_months'] ?> months</span></div>
    <div class="field-row">
        <span>Compensation</span>
        <span><?php
            if ((int)$offer['is_paid'] === 1) {
                echo $offer['stipend_monthly'] !== null
                    ? 'Paid · €' . number_format((float)$offer['stipend_monthly'], 2) . ' / month'
                    : 'Paid · amount not stated';
            } else {
                echo 'Unpaid';
            }
        ?></span>
    </div>
    <?php if ($offer['type'] === 'company'): ?>
        <div class="field-row"><span>Location</span><span><?= htmlspecialchars($offer['location'] ?: '—') ?></span></div>
        <div class="field-row"><span>Remote</span><span><?= (int)$offer['is_remote'] === 1 ? 'Available' : 'On site' ?></span></div>
    <?php endif; ?>
</div>

<div class="card">
    <h3>Eligibility</h3>
    <?php /*
        Eligibility is not a per-offer setting any more, so showing this offer's
        own `min_cfu` and `required_program` would state a rule that is not in
        force. Both columns are still in the schema — older offers would be
        unreadable without them — but nothing decides anything with them.

        The credit number deliberately does not appear here. It lives in exactly
        one place, MIN_CFU in engines/config.py, and a second copy sitting in a
        template is how the two quietly stop agreeing.
    */ ?>
    <div class="field-row">
        <span>Credits</span>
        <span>Faculty-wide minimum — not set per offer</span>
    </div>
    <div class="field-row"><span>Programme</span><span>Open to any programme</span></div>

    <h3 style="margin-top:18px;">Required skills</h3>
    <?php if (empty($skills)): ?>
        <p style="font-size:13px;color:var(--slate-light);margin-top:8px;">
            No skills attached. Matching will fall back on the description text alone,
            which weakens the recommendation scores for this offer.
        </p>
    <?php else: ?>
        <table style="margin-top:10px;">
            <thead><tr><th>Skill</th><th>Importance</th><th>Minimum level</th></tr></thead>
            <tbody>
            <?php foreach ($skills as $s): ?>
                <tr>
                    <td><?= htmlspecialchars($s['name']) ?></td>
                    <td><span class="badge badge-<?= $s['importance'] === 'required' ? 'open' : 'draft' ?>"><?= htmlspecialchars(ucfirst($s['importance'])) ?></span></td>
                    <td><?= htmlspecialchars(ucfirst($s['minimum_proficiency'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="card">
    <h3>Posted by</h3>
    <div class="field-row"><span>Name</span><span><?= htmlspecialchars($posterName) ?></span></div>
    <div class="field-row"><span>Role</span><span><?= htmlspecialchars(ucfirst($offer['poster_role'])) ?></span></div>
    <div class="field-row"><span>Account email</span><span><?= htmlspecialchars($offer['poster_email']) ?></span></div>
    <?php if ($offer['contact_email']): ?>
        <div class="field-row"><span>Contact email for this offer</span><span><?= htmlspecialchars($offer['contact_email']) ?></span></div>
    <?php endif; ?>
    <?php if ($offer['poster_role'] === 'professor' && $offer['department']): ?>
        <div class="field-row"><span>Department</span><span><?= htmlspecialchars($offer['department']) ?></span></div>
    <?php endif; ?>
    <?php if ($offer['poster_role'] === 'company'): ?>
        <div class="field-row"><span>Industry</span><span><?= htmlspecialchars($offer['industry'] ?: '—') ?></span></div>
        <?php if ($offer['website']): ?>
            <div class="field-row"><span>Website</span><span><?= htmlspecialchars($offer['website']) ?></span></div>
        <?php endif; ?>
    <?php endif; ?>
    <div class="field-row"><span>Submitted</span><span><?= htmlspecialchars(date('d M Y, H:i', strtotime($offer['created_at']))) ?></span></div>
</div>

<div class="card">
    <h3><?= $isPending ? 'Decision' : 'Change decision' ?></h3>
    <?php if (!$isPending): ?>
        <p style="font-size:13px;color:var(--slate);margin:8px 0 14px;">
            This offer is currently
            <strong><?= htmlspecialchars(strtolower($statusLabel)) ?></strong>.
            Submitting again overrides that and notifies the poster of the new outcome.
        </p>
        <?php if ($offer['status'] === 'rejected' && !empty($offer['rejection_reason'])): ?>
            <p style="font-size:13px;color:var(--slate);margin:0 0 14px;padding:10px 12px;
                      background:var(--clay-red-bg);border-radius:6px;white-space:pre-wrap;">
                <strong>Reason given:</strong> <?= htmlspecialchars($offer['rejection_reason']) ?>
            </p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($offer['status'] === 'approved'): ?>
        <?php if ($cycleNow === 'APPLICATIONS_OPEN'): ?>
            <form method="POST" style="margin:0 0 18px;padding:12px 14px;
                                       background:var(--sea-green-bg);border-radius:6px;">
                <p style="font-size:13px;color:var(--slate);margin:0 0 10px;">
                    This offer is approved, but <strong>students cannot see it yet</strong>.
                    Publishing it makes it visible, adds it to the cycle that is running,
                    and recomputes every student's rankings so it appears in them.
                </p>
                <button type="submit" name="action" value="golive" class="btn btn-primary"
                        style="width:auto;display:inline-block;margin:0;">Go live</button>
                <p style="font-size:12px;color:var(--slate-light);margin:10px 0 0;">
                    Takes about 25 seconds. The ranking engine runs once for the whole
                    cohort rather than once per student, so leave the page open until it
                    comes back.
                </p>
            </form>
        <?php else: ?>
            <p style="font-size:13px;color:var(--slate);margin:0 0 18px;padding:10px 12px;
                      background:var(--amber-bg);border-radius:6px;">
                <strong>Approved, waiting to be published.</strong>
                An offer can only go live while applications are open, so that it joins a
                cycle students can actually apply to it in. This cycle is
                <strong><?= htmlspecialchars($cycleNow ?? 'not running') ?></strong>,
                so this offer waits for the next application window.
            </p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($offer['status'] === 'open' && $cycleNow !== 'APPLICATIONS_OPEN'): ?>
        <p style="font-size:13px;color:var(--slate);margin:8px 0 0;padding:10px 12px;
                  background:var(--amber-bg);border-radius:6px;">
            <strong>This offer is live and applications have closed.</strong>
            Students have already applied to it, so it can no longer be approved or
            rejected. The next cycle's application window is when offers can be
            decided again.
        </p>
    <?php else: ?>
    <form method="POST">
        <label for="reason">
            Reason / note
            <span style="font-weight:400;color:var(--slate-light);">
                — required when rejecting, optional when approving
            </span>
        </label>
        <textarea id="reason" name="reason" rows="3"
                  placeholder="e.g. The description does not state what the student will actually build."></textarea>

        <div style="margin-top:14px;">
            <button type="submit" name="action" value="approve" class="btn btn-primary"
                    style="width:auto;display:inline-block;">Approve</button>
            <button type="submit" name="action" value="reject" class="btn btn-secondary"
                    style="width:auto;display:inline-block;">Reject</button>
        </div>
        <p style="font-size:12px;color:var(--slate-light);margin-top:10px;">
            Either decision sends a notification to <?= htmlspecialchars($posterName) ?>.
        </p>
    </form>
    <?php endif; ?>
</div>

<?php
// The offer's history, last on the page and after every detail, because it is
// the record of how the offer got here rather than part of what it is.
$hist = $db->prepare(
    "SELECT h.event, h.message, h.created_at,
            u.first_name, u.last_name, u.role,
            c.name AS cycle_name
     FROM offer_history h
     LEFT JOIN users u ON u.id = h.actor_user_id
     LEFT JOIN academic_cycles c ON c.id = h.cycle_id
     WHERE h.offer_id = ?
     ORDER BY h.created_at ASC, h.id ASC"
);
$hist->execute([$offerId]);
$history = $hist->fetchAll();

$EVENT_LABEL = [
    'submitted' => 'Submitted for approval',
    'edited'    => 'Edited and resubmitted',
    'approved'  => 'Approved',
    'rejected'  => 'Rejected',
    'went_live' => 'Published to students',
];
$EVENT_COLOUR = [
    'submitted' => 'var(--slate)',
    'edited'    => 'var(--slate)',
    'approved'  => 'var(--sea-green)',
    'rejected'  => 'var(--clay-red)',
    'went_live' => 'var(--sea-green)',
];
?>

<div class="card">
    <h3 style="margin-top:0;">History</h3>
    <?php if (!$history): ?>
        <p style="font-size:13px;color:var(--slate-light);margin:0;">
            Nothing recorded for this offer yet.
        </p>
    <?php else: ?>
        <?php foreach ($history as $h): ?>
            <div style="padding:10px 0;border-bottom:1px solid var(--border);">
                <div style="font-size:13px;">
                    <strong style="color:<?= $EVENT_COLOUR[$h['event']] ?? 'var(--slate)' ?>;">
                        <?= htmlspecialchars($EVENT_LABEL[$h['event']] ?? $h['event']) ?>
                    </strong>
                    <span style="color:var(--slate-light);">
                        · <?= htmlspecialchars(date('d M Y, H:i', strtotime($h['created_at']))) ?>
                        <?php if ($h['first_name']): ?>
                            · <?= htmlspecialchars($h['first_name'] . ' ' . $h['last_name']) ?>
                            (<?= htmlspecialchars($h['role']) ?>)
                        <?php endif; ?>
                        <?php if ($h['cycle_name']): ?>
                            · <?= htmlspecialchars($h['cycle_name']) ?>
                        <?php endif; ?>
                    </span>
                </div>
                <?php if (!empty($h['message'])): ?>
                    <p style="font-size:13px;margin:6px 0 0;white-space:pre-wrap;">
                        <?= htmlspecialchars($h['message']) ?>
                    </p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php require '../includes/footer.php'; ?>