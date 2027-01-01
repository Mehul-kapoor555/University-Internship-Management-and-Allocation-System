<?php
/*
 * The poster's own view of one of their offers.
 *
 * This page did not exist before: a poster could post an offer and see it in a
 * list, but never open it. So the only place the full text, the skills and the
 * coordinator's reasons could be read was the coordinator's own page, which a
 * poster cannot reach.
 *
 * Editing is deliberately narrow. An offer can be changed only while the cycle
 * is in DRAFT - see offersCanBeEdited() - because once applications open,
 * students have seen the offer, applied to it, and built their preference order
 * around it. Changing its required skills at that point would invalidate
 * applications that were valid when they were made.
 */
require '../includes/db.php';
require '../includes/auth.php';
requireRole(['professor']);

$user = currentUser();
$activePage = 'my-offers';

$offerId = (int)($_GET['id'] ?? 0);

// Scoped to this poster on purpose. Without `posted_by_user_id` in the WHERE,
// any poster could read any other poster's offer by changing the number in the
// address bar.
$stmt = $db->prepare(
    "SELECT * FROM internship_offers WHERE id = ? AND posted_by_user_id = ?"
);
$stmt->execute([$offerId, $user['id']]);
$offer = $stmt->fetch();

if (!$offer) {
    require '../includes/header.php';
    echo '<div class="page-header"><h1>Offer not found</h1></div>';
    echo '<div class="card empty-state"><p>That offer does not exist, or it is not one of yours.</p>';
    echo '<p><a href="' . BASE_URL . '/professor/my-offers.php">Back to my offers</a></p></div>';
    require '../includes/footer.php';
    exit;
}

$stmt = $db->prepare(
    "SELECT s.name, os.importance, os.minimum_proficiency
     FROM offer_skills os JOIN skills s ON s.id = os.skill_id
     WHERE os.offer_id = ?
     ORDER BY os.importance ASC, s.name ASC"
);
$stmt->execute([$offerId]);
$skills = $stmt->fetchAll();

$canEdit = offersCanBeEdited($db);
$cycleNow = cycleState($db);

// Same wording the coordinator sees, so the two sides never describe the same
// offer differently. 'open' reads as "Live" because under the go-live flow that
// is what it means - approved and visible - while 'approved' means approved and
// NOT visible.
$STATUS_LABEL = [
    'draft'    => 'Waiting for review',
    'approved' => 'Approved · not yet live',
    'open'     => 'Live',
    'closed'   => 'Closed · all seats taken',
    'rejected' => 'Rejected',
];
$STATUS_BADGE = [
    'draft'    => 'badge-pending',
    'approved' => 'badge-pending',
    'open'     => 'badge-open',
    'closed'   => 'badge-closed',
    'rejected' => 'badge-rejected',
];

require '../includes/header.php';
?>

<div class="page-header">
    <h1><?= htmlspecialchars($offer['title']) ?></h1>
    <p>
        <span class="badge <?= $STATUS_BADGE[$offer['status']] ?? 'badge-pending' ?>">
            <?= htmlspecialchars($STATUS_LABEL[$offer['status']] ?? $offer['status']) ?>
        </span>
        <span style="color:var(--slate-light);margin-left:8px;">
            OFF-<?= str_pad($offer['id'], 4, '0', STR_PAD_LEFT) ?>
        </span>
    </p>
</div>

<p style="margin:-12px 0 20px;">
    <a href="<?= BASE_URL ?>/professor/my-offers.php">&larr; Back to my offers</a>
</p>

<?php if (isset($_GET['edited'])): ?>
    <div class="alert alert-success">
        Your changes were saved and the offer has gone back to the coordinator for approval.
    </div>
<?php endif; ?>

<?php if ($offer['status'] === 'rejected' && !empty($offer['rejection_reason'])): ?>
    <div class="alert alert-error">
        <strong>This offer was rejected.</strong>
        <?= htmlspecialchars($offer['rejection_reason']) ?>
    </div>
<?php endif; ?>

<div class="card">
    <h3 style="margin-top:0;">The offer</h3>
    <div class="field-row"><span>Domain</span><span><?= htmlspecialchars($offer['domain'] ?: '—') ?></span></div>
    <div class="field-row"><span>Seats</span><span><?= (int)$offer['filled'] ?> of <?= (int)$offer['capacity'] ?> filled</span></div>
    <div class="field-row"><span>Duration</span><span><?= (int)$offer['duration_months'] ?> months</span></div>
    <div class="field-row"><span>Paid</span><span>
        <?php if ($offer['is_paid']): ?>
            Yes<?= $offer['stipend_monthly'] !== null ? ' · ' . number_format((float)$offer['stipend_monthly'], 2) . ' / month' : '' ?>
        <?php else: ?>
            No
        <?php endif; ?>
    </span></div>
    <div class="field-row"><span>Contact</span><span><?= htmlspecialchars($offer['contact_email'] ?: '—') ?></span></div>

    <label style="margin-top:18px;display:block;">Description</label>
    <p style="font-size:13px;white-space:pre-wrap;margin:6px 0 0;"><?= htmlspecialchars($offer['description']) ?></p>
</div>

<div class="card">
    <h3 style="margin-top:0;">Skills</h3>
    <?php if (!$skills): ?>
        <p style="font-size:13px;color:var(--slate-light);margin:0;">
            No skills listed. Every student is eligible on skills alone.
        </p>
    <?php else: ?>
        <?php foreach ($skills as $s): ?>
            <div class="field-row">
                <span><?= htmlspecialchars($s['name']) ?></span>
                <span>
                    <?= $s['importance'] === 'required' ? '<strong>required</strong>' : 'preferred' ?>
                    · <?= htmlspecialchars($s['minimum_proficiency']) ?>
                </span>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h3 style="margin-top:0;">Editing</h3>
    <?php if ($canEdit): ?>
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px;">
            Changing anything sends the offer back to the coordinator for approval, and it
            stays out of sight until they approve it and publish it again.
        </p>
        <a href="<?= BASE_URL ?>/professor/post-offer.php?id=<?= (int)$offer['id'] ?>"
           class="btn btn-primary" style="width:auto;display:inline-block;">Edit this offer</a>
    <?php else: ?>
        <p style="font-size:13px;color:var(--slate);margin:0;padding:10px 12px;
                  background:var(--amber-bg);border-radius:6px;">
            <strong>This offer cannot be edited now.</strong>
            Offers can only be changed while a cycle is being set up, before applications
            open — after that, students have already applied against what it says. This
            cycle is <strong><?= htmlspecialchars($cycleNow ?? 'not running') ?></strong>.
        </p>
    <?php endif; ?>
</div>

<?php
// The history, last on the page and after every detail, because it is the
// record of how the offer got here rather than part of what it is.
$hist = $db->prepare(
    "SELECT h.event, h.message, h.created_at,
            u.first_name, u.last_name, u.role, c.name AS cycle_name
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
        <p style="font-size:13px;color:var(--slate-light);margin:0;">Nothing recorded yet.</p>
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
