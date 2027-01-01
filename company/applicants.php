<?php
require '../includes/db.php';
require '../includes/auth.php';
require '../includes/engine_runner.php';
requireRole(['company']);

$user = currentUser();
$activePage = 'applicants';
$refreshError = '';

// Applicants are shown for the cycle running now. Applications carry a cycle,
// and without the filter an offer listed applicants from every cycle it has
// ever been open in.
$cycleId = activeCycleId($db);

// Whether this poster may still change anything. See postersCanRank() in
// functions.php for why the window is RANKING_OPEN and not wider.
$canRank = postersCanRank($db);

// Load this company's offers (with app counts)
$stmt = $db->prepare("
    SELECT o.id, o.title, o.status, o.filled, o.capacity,
           (SELECT COUNT(*) FROM applications a
             WHERE a.offer_id = o.id AND a.cycle_id = ? AND a.status != 'withdrawn') AS app_count
    FROM internship_offers o
    WHERE o.posted_by_user_id = ?
    ORDER BY o.status = 'open' DESC, o.created_at DESC
");
$stmt->execute([$cycleId, $user['id']]);
$offers = $stmt->fetchAll();

$selectedOfferId = (int)($_GET['offer_id'] ?? 0);

// Handle status change (accept/reject)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['application_id']) && $canRank) {
    $appId = (int)$_POST['application_id'];
    $newStatus = $_POST['new_status'] ?? '';
    if (in_array($newStatus, ['accepted', 'rejected'], true)) {
        $stmt = $db->prepare("
            UPDATE applications a
            JOIN internship_offers o ON o.id = a.offer_id
            SET a.status = ?
            WHERE a.id = ? AND o.posted_by_user_id = ?
        ");
        $stmt->execute([$newStatus, $appId, $user['id']]);

        // Notify student
        $stmt = $db->prepare("
            SELECT s.user_id, o.title
            FROM applications a
            JOIN students s ON s.id = a.student_id
            JOIN internship_offers o ON o.id = a.offer_id
            WHERE a.id = ?
        ");
        $stmt->execute([$appId]);
        if ($row = $stmt->fetch()) {
            notify($db, $row['user_id'],
                'Application ' . $newStatus,
                'Your application to "' . $row['title'] . '" was ' . $newStatus . '.',
                $newStatus === 'accepted' ? 'success' : 'info',
                BASE_URL . '/applications.php');
        }
    }
}

// Handle rank refresh

// Load ranked applicants for the selected offer
/*
 * Saving the poster's own order.
 *
 * This used to live on a separate "Rank applicants" page. Two pages listing the
 * same people in two different orders - the algorithm's on one, the poster's on
 * the other - was the confusing part, so the list here IS the ranking: the
 * cards are dragged into place and saved in one step.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ranked_ids'])
    && $selectedOfferId && $canRank) {
    $rankedIds = json_decode($_POST['ranked_ids'], true);
    if (is_array($rankedIds)) {
        $own = $db->prepare("SELECT id FROM internship_offers WHERE id = ? AND posted_by_user_id = ?");
        $own->execute([$selectedOfferId, $user['id']]);
        if ($own->fetch()) {
            $db->prepare("DELETE FROM offer_rankings WHERE offer_id = ? AND cycle_id = ?")
               ->execute([$selectedOfferId, $cycleId]);
            $ins = $db->prepare(
                "INSERT INTO offer_rankings (offer_id, student_id, `rank`, cycle_id, source)
                 VALUES (?, ?, ?, ?, 'manual')"
            );
            foreach ($rankedIds as $position => $studentId) {
                $ins->execute([$selectedOfferId, (int)$studentId, $position + 1, $cycleId]);
            }
            $rankSaved = true;
        }
    }
}

$applicants = [];
$selectedOffer = null;
if ($selectedOfferId) {
    // Confirm ownership
    $stmt = $db->prepare("SELECT * FROM internship_offers WHERE id = ? AND posted_by_user_id = ?");
    $stmt->execute([$selectedOfferId, $user['id']]);
    $selectedOffer = $stmt->fetch();

    if ($selectedOffer) {
        // Auto-run engine if no rankings yet for this offer
        $stmt = $db->prepare("SELECT COUNT(*) FROM applicant_rankings WHERE offer_id = ?");
        $stmt->execute([$selectedOfferId]);
        if ((int)$stmt->fetchColumn() === 0 && $canRank) {
            // Outside the ranking window there is nothing to produce an ordering
            // for, and this is a ~20 second engine run on every page open.
            $result = EngineRunner::run('applicant_ranking', ['offer-id' => $selectedOfferId]);
            if (!$result['success'] && !$refreshError) {
                $refreshError = 'Auto-ranking failed: ' . $result['error'];
            }
        }

        $stmt = $db->prepare("
            SELECT ar.*, a.status, a.applied_at, a.cover_letter,
                   s.matricola, s.program, s.total_cfu,
                   u.first_name, u.last_name, u.email,
                   orank.`rank` AS manual_rank
            FROM applicant_rankings ar
            JOIN applications a ON a.id = ar.application_id
            JOIN students s ON s.id = ar.student_id
            JOIN users u ON u.id = s.user_id
            LEFT JOIN offer_rankings orank
                   ON orank.offer_id = ar.offer_id
                  AND orank.student_id = ar.student_id
                  AND orank.cycle_id = ?
            WHERE ar.offer_id = ? AND a.cycle_id = ?
            ORDER BY (orank.`rank` IS NULL) ASC,
                     orank.`rank` ASC,
                     ar.rank_position ASC
        ");
        $stmt->execute([$cycleId, $selectedOfferId, $cycleId]);
        $applicants = $stmt->fetchAll();
    }
}

require '../includes/header.php';
?>

<div class="page-header">
    <h1>Applicants</h1>
    <p>Select one of your offers to see applicants, ranked by fit.</p>
</div>

<?php if ($refreshError): ?><div class="alert alert-error"><?= htmlspecialchars($refreshError) ?></div><?php endif; ?>

<?php if (empty($offers)): ?>
    <div class="card empty-state"><p>You haven't posted any offers yet.</p></div>
<?php else: ?>

    <div class="card">
        <form method="GET">
            <label for="offer_id">Choose offer</label>
            <select id="offer_id" name="offer_id" onchange="this.form.submit()">
                <option value="">— Pick one of your offers —</option>
                <?php foreach ($offers as $o): ?>
                    <option value="<?= $o['id'] ?>" <?= $selectedOfferId === (int)$o['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($o['title']) ?> · <?= (int)$o['app_count'] ?> applicant<?= $o['app_count'] == 1 ? '' : 's' ?>
                        (<?= htmlspecialchars($o['status']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if ($selectedOffer): ?>

        <?php if (empty($applicants)): ?>
            <div class="card empty-state"><p>No applicants yet for this offer.</p></div>
        <?php else: ?>

            <div class="card" style="display:flex;justify-content:space-between;align-items:center;">
                <div>
                    <h3 style="margin:0;"><?= htmlspecialchars($selectedOffer['title']) ?></h3>
                    <p style="margin:4px 0 0;font-size:13px;color:var(--slate);">
                        <?= count($applicants) ?> applicant<?= count($applicants) == 1 ? '' : 's' ?> · ranked by fit
                    </p>
                </div>
                <?php if ($canRank): ?>
                    <?php
                    /*
                     * This used to re-run the ranking engine - twenty seconds to
                     * recompute numbers that cannot have changed. Nothing that
                     * feeds them moves during the ranking window: student
                     * profiles lock when applications close, offers can only be
                     * edited in DRAFT, and no new applicant can arrive.
                     *
                     * What it does now is put the cards back into the order the
                     * algorithm suggested, in the browser, instantly. It is the
                     * only way back once a poster has saved an order of their
                     * own. Nothing is written until they press Save.
                     */
                    ?>
                    <button type="button" id="reset-order" class="btn btn-secondary" style="width:auto;">
                        ↻ Reset
                    </button>
                <?php endif; ?>
            </div>

            <?php if ($canRank): ?>
                <p style="font-size:13px;color:var(--slate);margin:0 0 14px;">
                    Drag the cards into the order you want, then save. The order you save is
                    what the matching uses. Rejected applicants are left out of it entirely.
                </p>
            <?php else: ?>
                <p style="font-size:13px;color:var(--slate);margin:0 0 14px;padding:10px 12px;
                          background:var(--amber-bg);border-radius:6px;">
                    <strong>The ranking window is not open.</strong>
                    This is the order as it stood when ranking closed. You can open any
                    applicant, but nothing here can be changed or reordered.
                </p>
            <?php endif; ?>

            <?php
            /*
             * The list is a plain div, NOT a form, and the Save button lives in its
             * own form below it.
             *
             * Each card carries its own Accept and Reject forms. If the list were a
             * form those would be forms inside a form, which the HTML parser simply
             * discards - the same defect that left the old Refresh button doing
             * nothing for months. Keeping the list outside any form makes the
             * Accept/Reject forms siblings rather than children, and script fills
             * the hidden order field at submit time.
             */
            ?>
            <div id="rank-list">
            <?php $position = 0; ?>
            <?php foreach ($applicants as $app): ?>
                <?php
                $position++;
                $scorePct = round((float)$app['final_score'] * 100);
                ?>
                <div class="card pref-item"
                     data-student-id="<?= (int)$app['student_id'] ?>"
                     data-suggested="<?= (int)$app['rank_position'] ?>"
                     <?= $canRank ? 'draggable="true"' : '' ?>
                     style="display:flex;align-items:flex-start;gap:14px;padding:14px 16px;
                            margin-bottom:10px;<?= $canRank ? 'cursor:move;' : '' ?>">

                    <?php if ($canRank): ?>
                        <span style="color:var(--slate-light);font-size:18px;line-height:1;">&#9776;</span>
                    <?php endif; ?>
                    <span class="pref-rank"
                          style="font-weight:600;color:var(--strait-blue);min-width:18px;">
                        <?= $position ?>
                    </span>

                    <span style="font-weight:600;font-size:13px;min-width:44px;
                                 color:<?= $scorePct >= 62 ? 'var(--sea-green)' : ($scorePct >= 32 ? 'var(--mosaic-gold)' : 'var(--clay-red)') ?>;">
                        <?= $scorePct ?>%
                    </span>

                    <div style="flex:1;min-width:0;">
                        <a href="<?= BASE_URL ?>/company/student-profile.php?student_id=<?= (int)$app['student_id'] ?>&offer_id=<?= $selectedOfferId ?>"
                           style="font-weight:600;">
                            <?= htmlspecialchars($app['first_name'] . ' ' . $app['last_name']) ?>
                        </a>
                        <div style="font-size:12px;color:var(--slate-light);margin-top:2px;">
                            <?= htmlspecialchars($app['matricola']) ?> ·
                            <?= htmlspecialchars($app['program']) ?> ·
                            <?= (int)$app['total_cfu'] ?> CFU ·
                            applied <?= htmlspecialchars(date('d M Y', strtotime($app['applied_at']))) ?>
                            <?php if ($app['status'] !== 'pending'): ?>
                                <span class="badge badge-<?= $app['status'] ?>" style="margin-left:4px;">
                                    <?= htmlspecialchars($app['status']) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <p style="font-size:12px;color:var(--slate);margin:6px 0 0;">
                            <?= htmlspecialchars($app['explanation']) ?>
                        </p>
                    </div>

                    <?php if ($app['status'] === 'pending' && $canRank): ?>
                        <div style="display:flex;flex-direction:column;gap:5px;">
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="offer_id" value="<?= $selectedOfferId ?>">
                                <input type="hidden" name="application_id" value="<?= $app['application_id'] ?>">
                                <input type="hidden" name="new_status" value="accepted">
                                <button type="submit" class="btn btn-primary"
                                        style="width:auto;padding:4px 10px;font-size:12px;">Accept</button>
                            </form>
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="offer_id" value="<?= $selectedOfferId ?>">
                                <input type="hidden" name="application_id" value="<?= $app['application_id'] ?>">
                                <input type="hidden" name="new_status" value="rejected">
                                <button type="submit" class="btn btn-secondary"
                                        style="width:auto;padding:4px 10px;font-size:12px;">Reject</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>

            <?php if ($canRank): ?>
                <form method="POST" id="rank-save-form" style="margin-top:4px;">
                    <input type="hidden" name="offer_id" value="<?= $selectedOfferId ?>">
                    <input type="hidden" name="ranked_ids" id="ranked-ids">
                    <button type="submit" class="btn btn-primary" style="width:auto;">Save ranking</button>
                </form>
            <?php endif; ?>

            <script>
            (function () {
                var list = document.getElementById('rank-list');
                if (!list) return;

                function renumber() {
                    list.querySelectorAll('.pref-item').forEach(function (el, i) {
                        el.querySelector('.pref-rank').textContent = (i + 1);
                    });
                }
                renumber();

                var form = document.getElementById('rank-save-form');
                if (!form) return;   // window closed: numbers only, nothing draggable

                var dragging = null;
                list.addEventListener('dragstart', function (e) {
                    var item = e.target.closest('.pref-item');
                    if (!item) return;
                    dragging = item;
                    item.style.opacity = '0.4';
                });
                list.addEventListener('dragend', function () {
                    if (!dragging) return;
                    dragging.style.opacity = '1';
                    dragging = null;
                    renumber();
                });
                list.addEventListener('dragover', function (e) {
                    e.preventDefault();
                    if (!dragging) return;
                    var after = afterElement(list, e.clientY);
                    if (after == null) list.appendChild(dragging);
                    else list.insertBefore(dragging, after);
                });
                function afterElement(container, y) {
                    var els = Array.prototype.slice.call(
                        container.querySelectorAll('.pref-item:not([style*="opacity: 0.4"])'));
                    return els.reduce(function (closest, child) {
                        var box = child.getBoundingClientRect();
                        var offset = y - box.top - box.height / 2;
                        if (offset < 0 && offset > closest.offset) return { offset: offset, element: child };
                        return closest;
                    }, { offset: Number.NEGATIVE_INFINITY }).element;
                }

                var reset = document.getElementById('reset-order');
                if (reset) {
                    reset.addEventListener('click', function () {
                        Array.prototype.slice.call(list.querySelectorAll('.pref-item'))
                            .sort(function (a, b) {
                                return parseInt(a.dataset.suggested, 10) - parseInt(b.dataset.suggested, 10);
                            })
                            .forEach(function (el) { list.appendChild(el); });
                        renumber();
                    });
                }

                form.addEventListener('submit', function () {
                    var ids = Array.prototype.map.call(
                        list.querySelectorAll('.pref-item'),
                        function (el) { return parseInt(el.dataset.studentId, 10); });
                    document.getElementById('ranked-ids').value = JSON.stringify(ids);
                });
            })();
            </script>

        <?php endif; ?>

    <?php endif; ?>

<?php endif; ?>

<?php require '../includes/footer.php'; ?>