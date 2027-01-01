<?php
require 'includes/db.php';
require 'includes/auth.php';
require 'includes/engine_runner.php';
requireLogin();

$user = currentUser();
$activePage = 'internships';

// Offers stay hidden from students until the coordinator opens applications.
// Before that the cycle is still being prepared, so there is nothing for a
// student to look at yet.
$canBrowse = studentsCanBrowse($db);

// Browsing and scoring are two different permissions.
//
// A student may keep LOOKING at the offers after the coordinator closes
// applications - that is what $canBrowse above allows. What they may no longer
// do is cause the engine to run, because the engine rewrites their rows in
// `eligibility`, and the matching runs on those rows as they stood at the close.
// Re-running it afterwards would quietly replace the answers the matching was
// built on.
//
// So: the page still renders, the Refresh button and the first-visit auto-run
// do not.
$canApply = studentsCanApply($db);

// Handle manual refresh (student only)
$refreshError = '';
$studentId = null;

if ($user['role'] === 'student' && $canBrowse) {
    $stmt = $db->prepare("SELECT id FROM students WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $studentRow = $stmt->fetch();
    $studentId = $studentRow['id'] ?? null;

    // If the engine has never run for this student, run it once (first visit).
    //
    // This asks `eligibility`, not `recommendation_scores`. The score table only
    // gets a row for an offer the student IS eligible for, so a student who
    // qualifies for nothing leaves no trace in it — the count came back 0 on
    // every single page load and MiniLM was re-run from scratch, 15–20 seconds,
    // for ever, with nothing on screen to explain the wait.
    //
    // `eligibility` gets a row per offer whatever the verdict, so it answers
    // "has the engine run for this student?" honestly. auto_ranking.php has
    // asked the right table since it hit exactly this.
    //
    // The new credit floor makes this matter rather more than it did: a student
    // below the minimum is eligible for nothing BY DESIGN, so what used to be an
    // edge case is now the normal experience for every one of them.
    $stmt = $db->prepare("SELECT COUNT(*) FROM eligibility WHERE student_id = ?");
    $stmt->execute([$studentId]);
    if ($studentId && $canApply && (int)$stmt->fetchColumn() === 0) {
        $result = EngineRunner::run('recommendation', ['student-id' => $studentId]);
        if (!$result['success'] && !$refreshError) {
            $refreshError = 'Auto-ranking failed on first load: ' . $result['error'];
        }
    }
}

// Filters (kept even in ranked view — a student can still narrow by type/paid)
$typeFilter = $_GET['type'] ?? '';
$domainFilter = $_GET['domain'] ?? '';
$paidOnly = isset($_GET['paid_only']);

// --------------------------------------------------------
// STUDENT: eligible ranked + ineligible ranked (two sections)
// --------------------------------------------------------
$eligibleOffers = [];
$ineligibleOffers = [];
$offerSkillsById = [];
$gapsByOffer = [];

if ($user['role'] === 'student' && $studentId && $canBrowse) {

    // Eligible: driven by recommendation_scores (ranked)
    $sql = "SELECT rs.score, rs.rank_position, rs.explanation,
                   ss.cosine_similarity, ss.skill_depth,
                   o.*, COALESCE(c.company_name, CONCAT(u.first_name, ' ', u.last_name)) AS poster_name
            FROM recommendation_scores rs
            JOIN internship_offers o ON o.id = rs.offer_id
            JOIN users u ON u.id = o.posted_by_user_id
            LEFT JOIN companies c ON c.user_id = u.id
            LEFT JOIN similarity_scores ss ON ss.student_id = rs.student_id AND ss.offer_id = rs.offer_id
            WHERE rs.student_id = ? AND o.status = 'open'";
    $params = [$studentId];
    if ($typeFilter !== '') { $sql .= " AND o.type = ?"; $params[] = $typeFilter; }
    if ($domainFilter !== '') { $sql .= " AND o.domain LIKE ?"; $params[] = '%' . $domainFilter . '%'; }
    if ($paidOnly) { $sql .= " AND o.is_paid = 1"; }
    $sql .= " ORDER BY rs.rank_position ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $eligibleOffers = $stmt->fetchAll();

    // Ineligible: all open offers NOT in recommendation_scores for this student.
    // Shown for information, so students can see what they *could* qualify for
    // once they meet the requirements.
    $sql = "SELECT o.*, e.reason AS ineligibility_reason,
                   COALESCE(c.company_name, CONCAT(u.first_name, ' ', u.last_name)) AS poster_name
            FROM internship_offers o
            LEFT JOIN eligibility e ON e.offer_id = o.id AND e.student_id = ?
            JOIN users u ON u.id = o.posted_by_user_id
            LEFT JOIN companies c ON c.user_id = u.id
            WHERE o.status = 'open'
              AND o.id NOT IN (SELECT offer_id FROM recommendation_scores WHERE student_id = ?)";
    $params = [$studentId, $studentId];
    if ($typeFilter !== '') { $sql .= " AND o.type = ?"; $params[] = $typeFilter; }
    if ($domainFilter !== '') { $sql .= " AND o.domain LIKE ?"; $params[] = '%' . $domainFilter . '%'; }
    if ($paidOnly) { $sql .= " AND o.is_paid = 1"; }
    $sql .= " ORDER BY o.created_at DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $ineligibleOffers = $stmt->fetchAll();

    // A12. Every required skill this student is short of, per offer.
    //
    // `eligibility.reason` carries one blocker - the first the engine hit - which
    // is enough for a verdict but makes a student fix one skill, come back, and
    // be told about the next one. This is the whole list, in one query for all
    // offers rather than one per card.
    $gapsByOffer = [];
    $stmt = $db->prepare(
        "SELECT cg.offer_id, cg.gap_type, s.name,
                os.minimum_proficiency AS needed
         FROM competency_gaps cg
         JOIN skills s ON s.id = cg.skill_id
         LEFT JOIN offer_skills os
                ON os.offer_id = cg.offer_id AND os.skill_id = cg.skill_id
         WHERE cg.student_id = ?
         ORDER BY cg.offer_id, s.name"
    );
    $stmt->execute([$studentId]);
    foreach ($stmt->fetchAll() as $g) {
        $gapsByOffer[(int)$g['offer_id']][] = $g;
    }

    // Preload skills for all listed offers
    $allOfferIds = array_merge(array_column($eligibleOffers, 'id'), array_column($ineligibleOffers, 'id'));
    if (!empty($allOfferIds)) {
        $in = implode(',', array_fill(0, count($allOfferIds), '?'));
        $stmt = $db->prepare(
            "SELECT os.offer_id, os.importance, os.minimum_proficiency, s.name
             FROM offer_skills os JOIN skills s ON s.id = os.skill_id
             WHERE os.offer_id IN ($in)
             ORDER BY os.importance ASC, s.name ASC"
        );
        $stmt->execute($allOfferIds);
        foreach ($stmt->fetchAll() as $row) {
            $offerSkillsById[$row['offer_id']][] = $row;
        }

        // Also load competency gaps for the eligible offers (drives the chip strip)
        $eligibleIds = array_column($eligibleOffers, 'id');
        if (!empty($eligibleIds)) {
            $in2 = implode(',', array_fill(0, count($eligibleIds), '?'));
            $stmt = $db->prepare("
                SELECT cg.offer_id, cg.gap_type, s.name AS skill_name
                FROM competency_gaps cg JOIN skills s ON s.id = cg.skill_id
                WHERE cg.student_id = ? AND cg.offer_id IN ($in2)
            ");
            $stmt->execute(array_merge([$studentId], $eligibleIds));
            foreach ($stmt->fetchAll() as $row) {
                $gapsByOffer[$row['offer_id']][] = $row;
            }
        }
    }
}

// --------------------------------------------------------
// NON-STUDENT: flat listing of open offers (no ranking)
// --------------------------------------------------------
$genericOffers = [];
if ($user['role'] !== 'student') {
    $sql = "SELECT o.*, COALESCE(c.company_name, CONCAT(u.first_name, ' ', u.last_name)) AS poster_name
            FROM internship_offers o
            JOIN users u ON u.id = o.posted_by_user_id
            LEFT JOIN companies c ON c.user_id = u.id
            WHERE o.status = 'open'";
    $params = [];
    if ($typeFilter !== '') { $sql .= " AND o.type = ?"; $params[] = $typeFilter; }
    if ($domainFilter !== '') { $sql .= " AND o.domain LIKE ?"; $params[] = '%' . $domainFilter . '%'; }
    if ($paidOnly) { $sql .= " AND o.is_paid = 1"; }
    $sql .= " ORDER BY o.created_at DESC";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $genericOffers = $stmt->fetchAll();

    if (!empty($genericOffers)) {
        $ids = array_column($genericOffers, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare(
            "SELECT os.offer_id, os.importance, os.minimum_proficiency, s.name
             FROM offer_skills os JOIN skills s ON s.id = os.skill_id
             WHERE os.offer_id IN ($in)
             ORDER BY os.importance ASC, s.name ASC"
        );
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $row) {
            $offerSkillsById[$row['offer_id']][] = $row;
        }
    }
}

require 'includes/header.php';
?>

<div class="page-header">
    <h1>Browse internships</h1>
    <?php if ($user['role'] === 'student'): ?>
        <p>Offers ranked by fit with your profile. Ineligible offers are shown below for reference.</p>
    <?php else: ?>
        <p>Open offers from companies and from professors running research projects.</p>
    <?php endif; ?>
</div>

<?php if ($refreshError): ?><div class="alert alert-error"><?= htmlspecialchars($refreshError) ?></div><?php endif; ?>

<form method="GET" class="filter-bar">
    <select name="type" onchange="this.form.submit()">
        <option value="">All types</option>
        <option value="company" <?= $typeFilter === 'company' ? 'selected' : '' ?>>Company</option>
        <option value="research" <?= $typeFilter === 'research' ? 'selected' : '' ?>>Research</option>
    </select>
    <input type="text" name="domain" placeholder="Filter by domain..." value="<?= htmlspecialchars($domainFilter) ?>">
    <label style="display:flex;align-items:center;gap:6px;font-size:13px;font-weight:normal;margin:0;">
        <input type="checkbox" name="paid_only" value="1" <?= $paidOnly ? 'checked' : '' ?> onchange="this.form.submit()" style="width:auto;">
        Paid only
    </label>
    <button type="submit" class="btn btn-secondary">Filter</button>
</form>

<?php
// ============================================================
// RENDER HELPERS (inline for a single-file page)
// ============================================================
function render_ranked_offer($offer, $skills, $gaps, $isEligible = true) {
    $poster = $offer['poster_name'];
    $offerId = (int)$offer['id'];
    ?>
    <div class="card offer-card <?= $isEligible ? 'offer-card-eligible' : 'offer-card-ineligible' ?>">
        <div class="protocol">OFF-<?= str_pad($offerId, 4, '0', STR_PAD_LEFT) ?></div>

        <?php if ($isEligible && isset($offer['score'])): ?>
            <?php $scorePct = round((float)$offer['score'] * 100); ?>
            <div class="rec-score-ring rec-score-<?= $scorePct >= 70 ? 'high' : ($scorePct >= 45 ? 'mid' : 'low') ?>" style="width:64px;height:64px;flex-shrink:0;">
                <span class="rec-score-value" style="font-size:22px;"><?= $scorePct ?></span>
                <span class="rec-score-suffix">%</span>
            </div>
        <?php endif; ?>

        <div style="flex:1;">
            <h3><?= htmlspecialchars($offer['title']) ?></h3>
            <p><?= htmlspecialchars(mb_strimwidth($offer['description'], 0, 160, '...')) ?></p>

            <div class="offer-meta">
                <span><?= htmlspecialchars($poster) ?></span>
                <span><?= htmlspecialchars(ucfirst($offer['type'])) ?></span>
                <?php if ($offer['domain']): ?><span><?= htmlspecialchars($offer['domain']) ?></span><?php endif; ?>
                <span><?= (int)$offer['filled'] ?>/<?= (int)$offer['capacity'] ?> filled</span>
                <?php if ($offer['is_paid']): ?>
                    <span class="badge badge-open" style="font-size:10px;">
                        Paid<?php if ($offer['stipend_monthly']): ?> · €<?= number_format((float)$offer['stipend_monthly'], 0) ?>/mo<?php endif; ?>
                    </span>
                <?php endif; ?>
                <?php if ($offer['is_remote']): ?><span class="badge badge-draft" style="font-size:10px;">Remote</span><?php endif; ?>
            </div>

            <?php if ($isEligible && !empty($offer['explanation'])): ?>
                <p style="margin-top:10px;font-size:13px;"><?= htmlspecialchars($offer['explanation']) ?></p>
            <?php endif; ?>

            <?php
            // A12. Prefer the full gap list over the single stored reason: the
            // list contains that reason and everything after it. The reason text
            // is still the fallback, and it is the only thing there is when the
            // blocker is credits rather than a skill - competency_gaps.skill_id
            // cannot be null, so a credit shortfall leaves no row here.
            $offerGaps = $gapsByOffer[(int)$offer['id']] ?? [];
            ?>
            <?php if (!$isEligible && !empty($offerGaps)): ?>
                <div style="margin-top:10px;font-size:13px;color:var(--clay-red);">
                    <strong>Not eligible — what this offer needs from you:</strong>
                    <ul style="margin:6px 0 0;padding-left:20px;">
                        <?php foreach ($offerGaps as $g): ?>
                            <li style="margin:3px 0;">
                                <?= htmlspecialchars($g['name']) ?>
                                <?php if (!empty($g['needed'])): ?>
                                    at <?= htmlspecialchars($g['needed']) ?>
                                <?php endif; ?>
                                <span style="color:var(--slate-light);">
                                    <?= $g['gap_type'] === 'missing'
                                        ? '— not on your profile'
                                        : '— you have it, but below that level' ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php elseif (!$isEligible && !empty($offer['ineligibility_reason'])): ?>
                <p style="margin-top:10px;font-size:13px;color:var(--clay-red);">
                    <strong>Not eligible:</strong> <?= htmlspecialchars($offer['ineligibility_reason']) ?>
                </p>
            <?php endif; ?>

            <?php if (!empty($skills)): ?>
                <div class="skill-tag-list">
                    <?php foreach ($skills as $sk): ?>
                        <span class="skill-tag skill-tag-<?= $sk['importance'] ?>">
                            <?= htmlspecialchars($sk['name']) ?>
                            <span class="skill-tag-level"><?= substr($sk['minimum_proficiency'], 0, 3) ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($isEligible && !empty($gaps)): ?>
                <div class="rec-gaps" style="margin-top:12px;padding-top:12px;">
                    <div class="rec-gaps-label">Gaps:</div>
                    <?php foreach ($gaps as $g): ?>
                        <span class="skill-tag skill-tag-outcome-<?= $g['gap_type'] === 'missing' ? 'missing' : 'insufficient' ?>">
                            <?= htmlspecialchars($g['skill_name']) ?>
                            <span class="skill-tag-level"><?= $g['gap_type'] ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <a href="<?= BASE_URL ?>/student/offer-detail.php?id=<?= $offerId ?>" class="btn btn-secondary">
            <?= $isEligible ? 'View &amp; apply' : 'View' ?>
        </a>
    </div>
    <?php
}

function render_plain_offer($offer, $skills) {
    ?>
    <div class="card offer-card">
        <div class="protocol">OFF-<?= str_pad($offer['id'], 4, '0', STR_PAD_LEFT) ?></div>
        <div style="flex:1;">
            <h3><?= htmlspecialchars($offer['title']) ?></h3>
            <p><?= htmlspecialchars(mb_strimwidth($offer['description'], 0, 160, '...')) ?></p>
            <div class="offer-meta">
                <span><?= htmlspecialchars($offer['poster_name']) ?></span>
                <span><?= htmlspecialchars(ucfirst($offer['type'])) ?></span>
                <?php if ($offer['domain']): ?><span><?= htmlspecialchars($offer['domain']) ?></span><?php endif; ?>
                <span><?= (int)$offer['filled'] ?>/<?= (int)$offer['capacity'] ?> filled</span>
                <?php if ($offer['is_paid']): ?><span class="badge badge-open" style="font-size:10px;">Paid</span><?php endif; ?>
                <?php if ($offer['is_remote']): ?><span class="badge badge-draft" style="font-size:10px;">Remote</span><?php endif; ?>
            </div>
            <?php if (!empty($skills)): ?>
                <div class="skill-tag-list">
                    <?php foreach ($skills as $sk): ?>
                        <span class="skill-tag skill-tag-<?= $sk['importance'] ?>">
                            <?= htmlspecialchars($sk['name']) ?>
                            <span class="skill-tag-level"><?= substr($sk['minimum_proficiency'], 0, 3) ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
?>

<?php if ($user['role'] === 'student'): ?>

    <?php if (!$canBrowse): ?>
        <div class="card empty-state">
            <p><strong>The internship cycle has not opened yet.</strong></p>
            <p>Offers will appear here once the coordinator opens applications.
               You will get a notification when that happens.</p>
        </div>
    <?php elseif (empty($eligibleOffers) && empty($ineligibleOffers)): ?>
        <div class="card empty-state"><p>No open offers match your filters.</p></div>
    <?php else: ?>

        <?php if (!empty($eligibleOffers)): ?>
            <h2 style="margin-top:32px;font-size:18px;color:var(--strait-blue);">
                Recommended for you
                <span style="font-size:12px;color:var(--slate-light);font-family:var(--font-mono);text-transform:uppercase;margin-left:8px;"><?= count($eligibleOffers) ?> eligible</span>
            </h2>
            <?php foreach ($eligibleOffers as $offer): ?>
                <?= render_ranked_offer($offer, $offerSkillsById[$offer['id']] ?? [], $gapsByOffer[$offer['id']] ?? [], true) ?>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="card empty-state"><p>No eligible offers yet — but here's what you could work toward:</p></div>
        <?php endif; ?>

        <?php if (!empty($ineligibleOffers)): ?>
            <h2 style="margin-top:40px;font-size:18px;color:var(--slate-light);">
                Not currently eligible
                <span style="font-size:12px;color:var(--slate-light);font-family:var(--font-mono);text-transform:uppercase;margin-left:8px;"><?= count($ineligibleOffers) ?></span>
            </h2>
            <?php foreach ($ineligibleOffers as $offer): ?>
                <?= render_ranked_offer($offer, $offerSkillsById[$offer['id']] ?? [], [], false) ?>
            <?php endforeach; ?>
        <?php endif; ?>

    <?php endif; ?>

<?php else: ?>

    <?php if (empty($genericOffers)): ?>
        <div class="card empty-state"><p>No open offers match your filters.</p></div>
    <?php else: ?>
        <?php foreach ($genericOffers as $offer): ?>
            <?= render_plain_offer($offer, $offerSkillsById[$offer['id']] ?? []) ?>
        <?php endforeach; ?>
    <?php endif; ?>

<?php endif; ?>

<?php require 'includes/footer.php'; ?>