<?php
require '../includes/db.php';   // also pulls in includes/functions.php
require '../includes/auth.php';
requireRole(['company']);

$user = currentUser();
// Posting no longer has its own menu entry, so keep "My offers" highlighted
// while the form is open — that is the section this page belongs to.
$activePage = 'my-offers';
$error = '';
$old = $_POST;

/*
 * This page posts a NEW offer, and with ?id=N it edits an existing one.
 *
 * One form for both, because an edit is the same set of answers as a post - a
 * second page would be the same fields twice, drifting apart the first time one
 * of them changes.
 */
$editId = (int)($_GET['id'] ?? 0);
$editOffer = null;
if ($editId > 0) {
    // Scoped to this poster. Without posted_by_user_id in the WHERE, anyone
    // could edit anyone's offer by changing the number in the address bar.
    $stmt = $db->prepare("SELECT * FROM internship_offers WHERE id = ? AND posted_by_user_id = ?");
    $stmt->execute([$editId, $user['id']]);
    $editOffer = $stmt->fetch() ?: null;
}
$editing = $editOffer !== null;

// An id that names an offer which is not this poster's must not quietly fall
// through into "post a new one". The page would then take the submitted fields
// and create an offer, which is not what anyone asked for - and the poster
// would be looking at a brand new offer believing they had edited an existing
// one.
if ($editId > 0 && !$editing) {
    require '../includes/header.php';
    echo '<div class="page-header"><h1>Offer not found</h1></div>';
    echo '<div class="card empty-state"><p>That offer does not exist, or it is not one of yours.</p>';
    echo '<p><a href="' . BASE_URL . '/company/my-offers.php">Back to my offers</a></p></div>';
    require '../includes/footer.php';
    exit;
}

// Posting is allowed while the cycle is being set up and while applications are
// open. Editing is narrower - DRAFT only - because after that students have
// applied against what the offer says. Both helpers live in functions.php with
// the reasoning written out.
$gateOpen = $editing ? offersCanBeEdited($db) : offersCanBePosted($db);

// Offers carry no deadline of their own. Applying is governed by the cycle:
// students can apply while the coordinator has applications open, and cannot
// once they are closed. A per-offer date would be a second, competing answer to
// a question the cycle already settles.

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $gateOpen) {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $domain = trim($_POST['domain'] ?? '');
    $capacity = max(1, (int)($_POST['capacity'] ?? 1));
    // Eligibility is not set per offer any more. One faculty-wide credit floor
    // applies to everything (MIN_CFU in engines/config.py), and the programme a
    // student is enrolled in stopped gating anything at all. The two columns
    // stay in the schema so older offers still read, and both are written NULL
    // from here so that nothing later mistakes a leftover number for a live
    // rule. The form no longer asks, because an answer nobody reads is a lie
    // told to the person filling it in.
    $minCfu = null;
    $requiredProgram = null;
    $durationMonths = max(1, (int)($_POST['duration_months'] ?? 3));
    $location = trim($_POST['location'] ?? '');
    $isRemote = isset($_POST['is_remote']) ? 1 : 0;
    $isPaid = isset($_POST['is_paid']) ? 1 : 0;

    // The stipend only exists for a paid position. If the box is unticked, any
    // amount that arrived is discarded rather than stored, so an unpaid offer
    // can never carry a stray figure from a half-filled form.
    $stipend = null;
    if ($isPaid && ($_POST['stipend_monthly'] ?? '') !== '') {
        $stipend = (float)$_POST['stipend_monthly'];
    }

    $contactEmail = trim($_POST['contact_email'] ?? '');

    // ---- validation ----
    if ($title === '' || $description === '') {
        $error = 'Title and description are required.';
    } elseif ($isPaid && $stipend !== null && $stipend < 0) {
        $error = 'The monthly stipend cannot be negative.';
    } else {
        if ($editing) {
            // The edit drops the offer back to 'draft', which is what puts it
            // into the coordinator's existing review queue. That is the whole
            // mechanism - no separate table of pending changes, no second
            // approval screen. It also means an edited offer must be approved
            // AND published again before students see it, which is what forces
            // the cohort rescore that keeps the cached scores honest.
            $stmt = $db->prepare(
                "UPDATE internship_offers
                 SET title = ?, description = ?, domain = ?, capacity = ?, min_cfu = ?,
                 required_program = ?, duration_months = ?, location = ?,
                 is_remote = ?, is_paid = ?, stipend_monthly = ?,
                 contact_email = ?, status = 'draft'
                 WHERE id = ? AND posted_by_user_id = ?"
            );
            $stmt->execute([$title, $description, $domain, $capacity, $minCfu,
                $requiredProgram, $durationMonths, $location, $isRemote,
                $isPaid, $stipend, $contactEmail, $editId, $user['id']]);
            $offerId = $editId;

            // Skills are replaced wholesale rather than diffed. The form posts
            // the complete list every time, so anything missing from it was
            // removed on purpose.
            $db->prepare("DELETE FROM offer_skills WHERE offer_id = ?")->execute([$offerId]);
        } else {
            $stmt = $db->prepare(
                "INSERT INTO internship_offers
                 (posted_by_user_id, type, title, description, domain, capacity, min_cfu,
                  required_program, duration_months, location, is_remote, is_paid,
                  stipend_monthly, contact_email, status)
                 VALUES (?, 'company', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')"
            );
            $stmt->execute([
                $user['id'], $title, $description, $domain, $capacity, $minCfu,
                $requiredProgram, $durationMonths, $location, $isRemote, $isPaid,
                $stipend, $contactEmail
            ]);
            $offerId = (int)$db->lastInsertId();
        }

        // Save offer skills
        if (isset($_POST['offer_skills']) && is_array($_POST['offer_skills'])) {
            $ins = $db->prepare(
                "INSERT INTO offer_skills (offer_id, skill_id, importance, minimum_proficiency)
                 VALUES (?, ?, ?, ?)"
            );
            foreach ($_POST['offer_skills'] as $skillId => $data) {
                $importance = in_array($data['importance'] ?? '', ['required','preferred'])
                    ? $data['importance'] : 'required';
                $minProf = in_array($data['minimum_proficiency'] ?? '', ['beginner','intermediate','advanced'])
                    ? $data['minimum_proficiency'] : 'beginner';
                $ins->execute([$offerId, (int)$skillId, $importance, $minProf]);
            }
        }

        // A draft offer is invisible until a coordinator approves it, so the
        // coordinators have to be told one is waiting. Without this the offer
        // sits in the review queue with nothing to announce it.
        $posterName = $user['name'];
        $cstmt = $db->query("SELECT id FROM users WHERE role = 'coordinator' AND is_active = 1");
        foreach ($cstmt->fetchAll() as $c) {
            notify(
                $db, $c['id'],
                'Offer awaiting review',
                $posterName . ' submitted "' . $title . '" for approval.',
                'action',
                BASE_URL . '/admin/offer-detail.php?id=' . $offerId
            );
        }

        logOfferEvent($db, $offerId, $editing ? 'edited' : 'submitted', (int)$user['id'],
                      $editing ? 'Edited by the poster and sent back for approval.' : null);

        if ($editing) {
            header('Location: ' . BASE_URL . '/company/offer-detail.php?id=' . $offerId . '&edited=1');
            exit;
        }
        header('Location: ' . BASE_URL . '/company/my-offers.php?posted=1');
        exit;
    }
}

/** Repopulate the form after a failed submit instead of discarding the work. */
function keep(array $old, string $field, string $fallback = ''): string {
    return htmlspecialchars($old[$field] ?? $fallback);
}
// On first opening an edit there is no POST to repopulate from, so the stored
// offer stands in for it and every keep() call below reads the saved value.
if ($editing && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $old = $editOffer;
}
$paidChecked = ($editing && $_SERVER['REQUEST_METHOD'] !== 'POST')
    ? (bool)$editOffer['is_paid']
    : isset($old['is_paid']);

// The skills already on the offer, in the shape the picker expects.
$existingOfferSkills = [];
if ($editing) {
    $stmt = $db->prepare(
        "SELECT os.skill_id AS id, s.name, os.importance, os.minimum_proficiency
         FROM offer_skills os JOIN skills s ON s.id = os.skill_id
         WHERE os.offer_id = ? ORDER BY s.name"
    );
    $stmt->execute([$editId]);
    $existingOfferSkills = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

require '../includes/header.php';
?>

<div class="page-header">
    <h1><?= $editing ? 'Edit offer' : 'Post an internship offer' ?></h1>
    <p>
        <?= $editing
            ? 'Saving sends this offer back to the coordinator for approval, and it stays out of sight until they approve and publish it again.'
            : 'New offers go to the coordinator for review before appearing publicly.' ?>
    </p>
</div>

<?php if (!$gateOpen): ?>
    <div class="alert alert-error">
        <?php if ($editing): ?>
            <strong>This offer cannot be edited now.</strong>
            Offers can only be changed while a cycle is being set up, before applications
            open — after that students have already applied against what it says.
        <?php else: ?>
            <strong>New offers cannot be posted now.</strong>
            An offer can be posted while a cycle is being set up or while applications are
            open. Later in the cycle there is no way to publish it, so it would have
            nowhere to go until the next one.
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<form method="POST" class="card form-narrow">
    <label for="title">Title</label>
    <input type="text" id="title" name="title" value="<?= keep($old, 'title') ?>" required>

    <label for="description">Description</label>
    <textarea id="description" name="description" required><?= keep($old, 'description') ?></textarea>

    <label for="domain">Domain</label>
    <input type="text" id="domain" name="domain" value="<?= keep($old, 'domain') ?>" placeholder="e.g. Web Development">

    <label for="capacity">Capacity (students)</label>
    <input type="number" id="capacity" name="capacity" value="<?= keep($old, 'capacity', '1') ?>" min="1">

    <label for="duration_months">Duration (months)</label>
    <input type="number" id="duration_months" name="duration_months" value="<?= keep($old, 'duration_months', '3') ?>" min="1">

    <label for="location">Location</label>
    <input type="text" id="location" name="location" value="<?= keep($old, 'location') ?>">

    <label><input type="checkbox" name="is_remote" style="width:auto;display:inline-block;margin-right:6px;"
                  <?= isset($old['is_remote']) ? 'checked' : '' ?>> Remote available</label>

    <label><input type="checkbox" id="is_paid" name="is_paid" style="width:auto;display:inline-block;margin-right:6px;"
                  onchange="toggleStipend()" <?= $paidChecked ? 'checked' : '' ?>> Paid internship</label>

    <!-- Only meaningful for a paid position, so it stays out of the way until
         the box above is ticked. -->
    <div id="stipend-block" style="<?= $paidChecked ? '' : 'display:none;' ?>">
        <label for="stipend_monthly">Monthly stipend (€)</label>
        <input type="number" id="stipend_monthly" name="stipend_monthly" step="0.01" min="0"
               value="<?= keep($old, 'stipend_monthly') ?>" placeholder="e.g. 500.00">
    </div>

    <label for="contact_email">Contact email (if different from your account)</label>
    <input type="email" id="contact_email" name="contact_email" value="<?= keep($old, 'contact_email') ?>">

    <label>Required skills</label>
    <div class="skill-picker"
         data-endpoint="<?= BASE_URL ?>/includes/skill-search.php"
         data-input-name="offer_skills"
         data-show-proficiency="false"
         data-show-importance="true"
         data-existing='<?= htmlspecialchars(json_encode($existingOfferSkills)) ?>'>
    </div>

    <?php if ($gateOpen): ?>
        <button type="submit" class="btn btn-primary" style="width:auto;margin-top:16px;">
            <?= $editing ? 'Save and send for approval' : 'Submit for review' ?>
        </button>
    <?php endif; ?>
</form>
<script src="<?= BASE_URL ?>/assets/js/skill-picker.js"></script>

<script>
function toggleStipend() {
    var paid = document.getElementById('is_paid').checked;
    var block = document.getElementById('stipend-block');
    block.style.display = paid ? '' : 'none';
    // Clear the amount when the position is switched back to unpaid, so a
    // figure typed and then abandoned is not silently submitted.
    if (!paid) document.getElementById('stipend_monthly').value = '';
}
toggleStipend();
</script>

<?php require '../includes/footer.php'; ?>