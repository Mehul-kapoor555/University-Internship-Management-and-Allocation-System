<?php
require '../includes/db.php';
require '../includes/auth.php';
requireRole(['coordinator']);

$activePage = 'offers-review';

/**
 * This page is now a queue, not a decision point.
 *
 * Approve and reject used to sit directly on this list, which meant a
 * coordinator could publish an offer to every student in the faculty without
 * ever having read past the first 200 characters of its description. The
 * decision now lives on offer-detail.php, where the full text, the eligibility
 * rules, the deadline and the required skills are all on screen first.
 */

// Flash message handed back by offer-detail.php after a decision.
$flash = '';
$flashWarn = '';
if (isset($_GET['rescore'])) {
    // The offer IS live - only the ranking rebuild failed. Saying "published"
    // first matters: the coordinator must not press Go live again to fix this.
    $flashWarn = 'Offer published, but the ranking rebuild failed. The offer is '
               . 'live and students can see it. Rankings catch up at the next '
               . 'close of applications.';
} elseif (isset($_GET['live'])) {
    $flash = 'Offer published. Students can see it now, and every ranking has '
           . 'been recomputed.';
} elseif (isset($_GET['approved'])) {
    $flash = 'Offer approved. It is not visible to students until you publish it '
           . 'with Go live, which you can do while applications are open.';
} elseif (isset($_GET['rejected'])) {
    $flash = 'Offer rejected. The poster has been notified with your reason.';
}

$offers = $db->query(
    "SELECT o.*,
            COALESCE(c.company_name, CONCAT(u.first_name, ' ', u.last_name)) AS poster_name,
            (SELECT COUNT(*) FROM offer_skills os WHERE os.offer_id = o.id)  AS skill_count
     FROM internship_offers o
     JOIN users u ON u.id = o.posted_by_user_id
     LEFT JOIN companies c ON c.user_id = u.id
     WHERE o.status = 'draft'
     ORDER BY o.created_at ASC"
)->fetchAll();

/*
 * Every offer, whatever its status, with a search.
 *
 * This used to be the eight most recently decided offers. That answered "what
 * did I just do" and nothing else: an offer rejected last month, or one that
 * filled up and closed, was not reachable from here at all. The queue above is
 * still the day-to-day job; this is the full record underneath it.
 */
$q = trim($_GET['q'] ?? '');

// Migration 022 renamed 'archived' to 'rejected' and added 'approved'.
// These five are the whole vocabulary; anything else is not a status an offer
// can hold, and the filter treats it as "all".
$VALID_STATUS = ['draft', 'approved', 'open', 'closed', 'rejected'];
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, $VALID_STATUS, true)) {
    $statusFilter = '';          // anything unrecognised means "all"
}

// The poster name is built by an expression, so the search has to repeat it
// rather than use the alias — an alias is not available to WHERE.
$posterExpr = "COALESCE(c.company_name, CONCAT(u.first_name, ' ', u.last_name))";

$sql = "SELECT o.id, o.title, o.status, o.type, o.capacity, o.filled, o.updated_at,
               $posterExpr AS poster_name
        FROM internship_offers o
        JOIN users u ON u.id = o.posted_by_user_id
        LEFT JOIN companies c ON c.user_id = u.id";

$where = [];
$params = [];
if ($q !== '') {
    $where[] = "(o.title LIKE ? OR $posterExpr LIKE ?)";
    $params[] = '%' . $q . '%';
    $params[] = '%' . $q . '%';
}
if ($statusFilter !== '') {
    $where[] = "o.status = ?";
    $params[] = $statusFilter;
}
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
// Waiting first, then live, then finished — the order a coordinator cares about.
$sql .= " ORDER BY FIELD(o.status,'draft','approved','open','closed','rejected'), o.updated_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$allOffers = $stmt->fetchAll();

// Counts for the filter buttons, so the page says how many of each there are
// before you click. Not affected by the search box.
// Keyed on every status up front, so a status with no offers still shows its
// tab with a zero rather than raising an undefined-key warning.
$counts = ['draft' => 0, 'approved' => 0, 'open' => 0, 'closed' => 0, 'rejected' => 0];
foreach ($db->query("SELECT status, COUNT(*) AS n FROM internship_offers GROUP BY status") as $row) {
    $counts[$row['status']] = (int)$row['n'];
}
$totalOffers = array_sum($counts);

// How each status reads on screen. 'closed' is an offer that filled up or was
// closed afterwards — it was never rejected, so it does not say so.
//
// 'approved' and 'open' are two different things now. 'approved' is the
// coordinator's yes on its own - students cannot see the offer. 'open' means it
// has been published and is visible. Both read differently on purpose: two rows
// labelled "Approved" would be unreadable side by side.
$STATUS_LABEL = [
    'draft'    => 'Pending review',
    'approved' => 'Approved · not live',
    'open'     => 'Live',
    'closed'   => 'Closed',
    'rejected' => 'Rejected',
];
$STATUS_BADGE = [
    'draft'    => 'badge-draft',
    'approved' => 'badge-pending',
    'open'     => 'badge-open',
    'closed'   => 'badge-closed',
    'rejected' => 'badge-rejected',
];

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Offers review</h1>
    <p>Offers waiting for approval before they appear publicly.
       Open an offer to read it in full, then approve or reject it there.</p>
</div>

<?php if ($flash): ?><div class="alert alert-success"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
<?php if ($flashWarn): ?><div class="alert alert-error"><?= htmlspecialchars($flashWarn) ?></div><?php endif; ?>

<?php if (empty($offers)): ?>
    <div class="card empty-state"><p>Nothing pending review.</p></div>
<?php else: ?>
    <p style="font-size:13px;color:var(--slate);margin-bottom:14px;">
        <strong><?= count($offers) ?></strong> offer<?= count($offers) === 1 ? '' : 's' ?> awaiting your decision.
    </p>

    <?php foreach ($offers as $offer): ?>
        <div class="card">
            <div class="protocol">OFF-<?= str_pad($offer['id'], 4, '0', STR_PAD_LEFT) ?></div>
            <h3><?= htmlspecialchars($offer['title']) ?></h3>
            <p><?= htmlspecialchars(mb_strimwidth($offer['description'], 0, 200, '...')) ?></p>

            <div class="offer-meta">
                <span><?= htmlspecialchars($offer['poster_name']) ?></span>
                <span><?= htmlspecialchars(ucfirst($offer['type'])) ?></span>
                <span><?= (int)$offer['capacity'] ?> place<?= (int)$offer['capacity'] === 1 ? '' : 's' ?></span>
                <span><?= (int)$offer['skill_count'] ?> skill<?= (int)$offer['skill_count'] === 1 ? '' : 's' ?></span>
            </div>

            <div style="margin-top:12px;">
                <a class="btn btn-primary" style="width:auto;display:inline-block;"
                   href="<?= BASE_URL ?>/admin/offer-detail.php?id=<?= $offer['id'] ?>">View details</a>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<div class="card">
    <h3 style="margin-top:0;">All offers</h3>
    <p style="font-size:13px;color:var(--slate);margin-top:0;">
        Every offer on the system, whatever has happened to it.
    </p>

    <form method="GET" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin:0;">
        <div style="flex:1 1 260px;">
            <label for="q" style="margin:0 0 6px;">Find an offer</label>
            <input type="text" id="q" name="q" value="<?= htmlspecialchars($q) ?>"
                   placeholder="Search by title or poster" style="margin:0;">
        </div>
        <?php /* The status filter rides along with the search, so the two combine. */ ?>
        <input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter) ?>">
        <button type="submit" class="btn btn-secondary" style="width:auto;">Search</button>
        <?php if ($q !== '' || $statusFilter !== ''): ?>
            <a href="<?= BASE_URL ?>/admin/offer-reviews.php" class="btn btn-secondary" style="width:auto;">Clear</a>
        <?php endif; ?>
    </form>

    <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap;">
        <?php
        $qs = $q !== '' ? '&q=' . urlencode($q) : '';
        $tabs = ['' => 'All (' . $totalOffers . ')'];
        foreach ($VALID_STATUS as $s) {
            $tabs[$s] = $STATUS_LABEL[$s] . ' (' . $counts[$s] . ')';
        }
        foreach ($tabs as $value => $label):
            $isOn = ($statusFilter === $value);
        ?>
            <a href="<?= BASE_URL ?>/admin/offer-reviews.php?status=<?= urlencode($value) . $qs ?>"
               class="btn <?= $isOn ? 'btn-primary' : 'btn-secondary' ?>"
               style="width:auto;padding:5px 12px;font-size:13px;"><?= htmlspecialchars($label) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($allOffers)): ?>
        <p style="margin:18px 0 0;color:var(--slate);">
            <?= ($q !== '' || $statusFilter !== '')
                ? 'No offer matches that.'
                : 'There are no offers on the system yet.' ?>
        </p>
    <?php else: ?>
        <p style="font-size:12px;color:var(--slate-light);margin:14px 0 0;">
            Showing <?= count($allOffers) ?> of <?= $totalOffers ?>.
        </p>
        <table style="margin-top:8px;">
            <thead>
            <tr><th>Offer</th><th>Poster</th><th>Type</th><th>Places</th><th>Status</th><th>Last change</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($allOffers as $r): ?>
                <tr>
                    <td><?= htmlspecialchars($r['title']) ?></td>
                    <td><?= htmlspecialchars($r['poster_name']) ?></td>
                    <td style="font-size:12px;color:var(--slate-light);"><?= htmlspecialchars(ucfirst($r['type'])) ?></td>
                    <td style="font-size:12px;color:var(--slate-light);">
                        <?= (int)$r['filled'] ?> / <?= (int)$r['capacity'] ?>
                    </td>
                    <td>
                        <span class="badge <?= $STATUS_BADGE[$r['status']] ?? 'badge-pending' ?>">
                            <?= htmlspecialchars($STATUS_LABEL[$r['status']] ?? $r['status']) ?>
                        </span>
                    </td>
                    <td style="font-size:12px;color:var(--slate-light);">
                        <?= htmlspecialchars(date('d M Y, H:i', strtotime($r['updated_at']))) ?>
                    </td>
                    <td><a href="<?= BASE_URL ?>/admin/offer-detail.php?id=<?= (int)$r['id'] ?>">Open →</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require '../includes/footer.php'; ?>