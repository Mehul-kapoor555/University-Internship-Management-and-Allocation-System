<?php
require 'includes/db.php';
require 'includes/auth.php';
require 'includes/engine_runner.php';
requireLogin();

$user = currentUser();
$activePage = 'profile';
$message = '';

// A11 / D-12. The six tracks a student can pick from, spelled EXACTLY as
// internship_offers.domain holds them.
//
// The scoring term compares these strings directly against the offer's domain,
// so a typo here does not throw - it scores zero, silently, for every student
// who picks that option. The question is a fixed list for the same reason:
// against free text, "Cloud", "Cloud Computing" and "cloud" are three different
// answers and none of them match.
$PREFERENCE_DOMAINS = [
    'Artificial Intelligence',
    'Cloud Computing',
    'Cybersecurity',
    'Data Science',
    'Software Engineering',
    'Web Development',
];

// Only ever consulted in the student branch below. Professors, companies and
// coordinators may edit their profile in any cycle state, exactly as before.
$canEdit = true;

if ($user['role'] === 'student') {
    $stmt = $db->prepare("SELECT * FROM students WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $profile = $stmt->fetch();

    // Once the coordinator closes applications the student side is read-only.
    //
    // The matching runs on the skills a student held at the moment of the close.
    // A skill added or removed afterwards would change the eligibility verdicts
    // the matching was built on, so a placement already won could start looking
    // unearned. Nothing here is lost - the window reopens with the next cycle.
    //
    // This is the same helper that already stops applying and re-ordering
    // preferences, so all three shut at the same moment.
    $canEdit = studentsCanApply($db);

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $profile && $canEdit) {
        $studentId = $profile['id'];

        // There are two forms on this page now, and they must not touch each
        // other's data. The skills form deletes and rewrites student_skills; if
        // the preference form submitted into that same branch, `skills` would be
        // absent from POST and every skill the student has would be deleted.
        //
        // Absent means 'profile', so a page cached from before this change still
        // behaves the way it used to.
        $section = ($_POST['section'] ?? 'profile') === 'preferences'
            ? 'preferences' : 'profile';

        if ($section === 'profile') {
            // ----------------------------------------------------------------
            // A13. Warn before a skill change breaks an application already in.
            //
            // Never withdraw anything automatically. Withdrawing is irreversible,
            // it punishes a mis-click, and the matcher refuses an ineligible
            // application anyway - so the application stays exactly where it is
            // and the student is told what they are about to do.
            //
            // Checked against the skills as they are ABOUT to be, not as they
            // are now. That is the whole point: the answer has to come before
            // the write, not after it.
            // ----------------------------------------------------------------
            $submittedSkills = [];
            if (isset($_POST['skills']) && is_array($_POST['skills'])) {
                foreach ($_POST['skills'] as $sid => $data) {
                    $lvl = in_array($data['proficiency'] ?? '', ['beginner','intermediate','advanced'], true)
                        ? $data['proficiency'] : 'beginner';
                    $submittedSkills[(int)$sid] = $lvl;
                }
            }

            // Same ladder as the engines keep in config.py. Duplicated here
            // because this check has to happen in PHP, before the write, and the
            // engine only ever sees the profile after it is saved.
            $RANK = ['beginner' => 1, 'intermediate' => 2, 'advanced' => 3];

            $confirmBreaks = [];
            if (!isset($_POST['confirm_skill_change'])) {
                $q = $db->prepare(
                    "SELECT o.title, os.minimum_proficiency, s.name AS skill_name, os.skill_id
                     FROM applications a
                     JOIN internship_offers o ON o.id = a.offer_id
                     JOIN offer_skills os ON os.offer_id = o.id AND os.importance = 'required'
                     JOIN skills s ON s.id = os.skill_id
                     WHERE a.student_id = ? AND a.cycle_id = ? AND a.status = 'pending'
                     ORDER BY o.title ASC, s.name ASC"
                );
                $q->execute([$studentId, activeCycleId($db)]);
                foreach ($q->fetchAll() as $r) {
                    $needed = $RANK[$r['minimum_proficiency']] ?? 1;
                    $willHave = $RANK[$submittedSkills[(int)$r['skill_id']] ?? ''] ?? 0;
                    if ($willHave < $needed) {
                        $confirmBreaks[$r['title']][] =
                            $r['skill_name'] . ' at ' . $r['minimum_proficiency'];
                    }
                }
            }

            if ($confirmBreaks) {
                // Nothing is written. The form is re-rendered below carrying what
                // was submitted, plus a hidden confirm flag, so pressing Save a
                // second time goes through.
                $pendingDescription = trim($_POST['competency_description'] ?? '');
                $pendingSkills = $submittedSkills;
            } else {

            $stmt = $db->prepare(
                "UPDATE students SET competency_description = ? WHERE user_id = ?"
            );
            $stmt->execute([trim($_POST['competency_description'] ?? ''), $user['id']]);

            $db->prepare("DELETE FROM student_skills WHERE student_id = ?")->execute([$studentId]);
            if (isset($_POST['skills']) && is_array($_POST['skills'])) {
                $ins = $db->prepare(
                    "INSERT INTO student_skills (student_id, skill_id, proficiency) VALUES (?, ?, ?)"
                );
                foreach ($_POST['skills'] as $skillId => $data) {
                    $prof = in_array($data['proficiency'] ?? '', ['beginner','intermediate','advanced'])
                        ? $data['proficiency'] : 'beginner';
                    $ins->execute([$studentId, (int)$skillId, $prof]);
                }
            }
            $savedWhat = 'Profile';

            // A13. The notification fires, but it is the weakest of the three
            // signals on purpose - notifications get buried. The confirmation
            // above and the standing mark on the applications list are what the
            // student actually sees.
            if (isset($_POST['confirm_skill_change'])) {
                notify(
                    $db, (int)$user['id'],
                    'Some applications no longer meet their requirements',
                    'You changed your skills while you had applications in. Those '
                        . 'applications have NOT been withdrawn - they stay where they '
                        . 'are, and they come back on their own if you put the skill '
                        . 'back. Check the marked rows on your applications page.',
                    'warning',
                    '/applications.php'
                );
            }

            }

        } else {
            // --------------------------------------------------------------
            // A11 / D-12. The preference profile.
            //
            // Every enum defaults to 'any', and 'any' means "not answered"
            // rather than "scores zero": preference_match renormalises over the
            // answered dimensions only, so leaving a question alone costs the
            // student nothing. An unrecognised value falls back to 'any' instead
            // of being stored - the only way to send one is by hand.
            // --------------------------------------------------------------
            $payPref = in_array($_POST['pref_pay'] ?? '', ['required', 'preferred', 'any'], true)
                ? $_POST['pref_pay'] : 'any';
            $modePref = in_array($_POST['pref_work_mode'] ?? '', ['onsite', 'remote', 'any'], true)
                ? $_POST['pref_work_mode'] : 'any';
            $settingPref = in_array($_POST['pref_setting'] ?? '', ['company', 'research', 'any'], true)
                ? $_POST['pref_setting'] : 'any';

            // The city only means anything for on-site. For "remote only" and
            // for "either" it is noise, and a stored answer nobody reads is how
            // a column starts lying. The form hides the field in those cases;
            // this makes sure a hidden field that still got submitted is
            // ignored rather than kept.
            $cityPref = null;
            if ($modePref === 'onsite') {
                $city = trim($_POST['pref_city'] ?? '');
                $cityPref = $city === '' ? null : mb_substr($city, 0, 200);
            }

            // At most two domains, from the fixed six. The checkboxes are capped
            // by script in the page, but script is advice - this is where it is
            // actually enforced.
            $chosen = [];
            foreach ((array)($_POST['pref_domains'] ?? []) as $d) {
                if (in_array($d, $PREFERENCE_DOMAINS, true) && !in_array($d, $chosen, true)) {
                    $chosen[] = $d;
                }
                if (count($chosen) === 2) {
                    break;
                }
            }

            // One row per student, overwritten. The SET list repeats the values
            // rather than using VALUES(), which MySQL 8 deprecates.
            $db->prepare(
                "INSERT INTO student_preference_profile
                   (student_id, pay, work_mode, preferred_city, setting, domain_1, domain_2)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   pay = ?, work_mode = ?, preferred_city = ?, setting = ?,
                   domain_1 = ?, domain_2 = ?"
            )->execute([
                $studentId, $payPref, $modePref, $cityPref, $settingPref,
                $chosen[0] ?? null, $chosen[1] ?? null,
                $payPref, $modePref, $cityPref, $settingPref,
                $chosen[0] ?? null, $chosen[1] ?? null,
            ]);
            $savedWhat = 'Preferences';
        }

        // Either form reruns the engine, because either one changes what the
        // scoring reads - but only when something was actually written.
        // $savedWhat is set by whichever branch above did the writing, and it
        // stays unset when A13's confirmation step held the save back. Running
        // the engine there would cost 20 seconds to recompute the profile that
        // is still on screen, and would tell the student their profile had been
        // updated when it had not.
        // D-12 is explicit about the preference form in particular: without
        // this, a student changes their answers, nothing moves, and the form
        // looks like it does nothing.
        if (!empty($savedWhat)) {
            $engineResult = EngineRunner::run('recommendation', ['student-id' => $studentId]);
            if ($engineResult['success']) {
                $message = $savedWhat . ' updated. Recommendations refreshed automatically.';
            } else {
                // The Refresh button this message used to point at was removed
                // in Increment 4a - it had never worked. Saving again retries.
                $message = $savedWhat . ' updated. (The recommendation refresh failed — saving again will retry it.)';
            }
        }

        $stmt = $db->prepare("SELECT * FROM students WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $profile = $stmt->fetch();
    }

} elseif ($user['role'] === 'professor') {
    $stmt = $db->prepare("SELECT * FROM professors WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $profile = $stmt->fetch();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $profile) {
        $stmt = $db->prepare(
            "UPDATE professors SET department = ?, expertise_description = ?, supervision_capacity = ? WHERE user_id = ?"
        );
        $stmt->execute([trim($_POST['department']), trim($_POST['expertise_description']), (int)$_POST['supervision_capacity'], $user['id']]);

        $profId = $profile['id'];
        $db->prepare("DELETE FROM professor_skills WHERE professor_id = ?")->execute([$profId]);
        if (isset($_POST['skills']) && is_array($_POST['skills'])) {
            $ins = $db->prepare(
                "INSERT INTO professor_skills (professor_id, skill_id, proficiency) VALUES (?, ?, ?)"
            );
            foreach ($_POST['skills'] as $skillId => $data) {
                $prof = in_array($data['proficiency'] ?? '', ['beginner','intermediate','advanced'])
                    ? $data['proficiency'] : 'beginner';
                $ins->execute([$profId, (int)$skillId, $prof]);
            }
        }

        $message = 'Profile updated.';
        $stmt = $db->prepare("SELECT * FROM professors WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $profile = $stmt->fetch();
    }

} elseif ($user['role'] === 'company') {
    $stmt = $db->prepare("SELECT * FROM companies WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $profile = $stmt->fetch();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $profile) {
        $stmt = $db->prepare(
            "UPDATE companies SET company_name = ?, industry = ?, website = ?, description = ? WHERE user_id = ?"
        );
        $stmt->execute([trim($_POST['company_name']), trim($_POST['industry']), trim($_POST['website']), trim($_POST['description']), $user['id']]);
        $message = 'Profile updated.';
        $stmt = $db->prepare("SELECT * FROM companies WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $profile = $stmt->fetch();
    }

} else {
    $stmt = $db->prepare("SELECT * FROM coordinators WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $profile = $stmt->fetch();
}

$academicRecords = [];
if ($user['role'] === 'student' && $profile) {
    $stmt = $db->prepare("SELECT * FROM academic_records WHERE student_id = ? ORDER BY exam_date DESC, id DESC");
    $stmt->execute([$profile['id']]);
    $academicRecords = $stmt->fetchAll();
}

require 'includes/header.php';
?>

<div class="page-header">
    <h1>My profile</h1>
    <p><?= htmlspecialchars($user['name']) ?> · <?= htmlspecialchars(ucfirst($user['role'])) ?></p>
</div>

<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<?php if (!$profile): ?>
    <div class="alert alert-error">Your <?= htmlspecialchars($user['role']) ?> profile record is missing — contact the coordinator's office.</div>

<?php elseif ($user['role'] === 'student'): ?>
    <?php
    $existingSkills = [];
    $stmt = $db->prepare(
        "SELECT ss.skill_id AS id, s.name, ss.proficiency
         FROM student_skills ss JOIN skills s ON s.id = ss.skill_id
         WHERE ss.student_id = ?"
    );
    $stmt->execute([$profile['id']]);
    $existingSkills = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // A13. When a change is waiting to be confirmed, the form has to show what
    // was submitted rather than what is stored - otherwise pressing Save again
    // would save the old skills straight back and the warning would be a lie.
    if (!empty($pendingSkills)) {
        $ids = array_keys($pendingSkills);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("SELECT id, name FROM skills WHERE id IN ($in) ORDER BY name");
        $stmt->execute($ids);
        $existingSkills = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $existingSkills[] = [
                'id' => (int)$s['id'],
                'name' => $s['name'],
                'proficiency' => $pendingSkills[(int)$s['id']],
            ];
        }
        $profile['competency_description'] = $pendingDescription;
    }

    // A11. The saved preference profile. Having no row is the normal starting
    // state, not an error - the row only exists once the form has been saved
    // once - so the defaults below stand in, and they are the same 'any' the
    // column defaults to.
    $stmt = $db->prepare(
        "SELECT pay, work_mode, preferred_city, setting, domain_1, domain_2
         FROM student_preference_profile WHERE student_id = ?"
    );
    $stmt->execute([$profile['id']]);
    $prefs = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
        'pay' => 'any', 'work_mode' => 'any', 'preferred_city' => null,
        'setting' => 'any', 'domain_1' => null, 'domain_2' => null,
    ];
    $prefDomains = array_values(array_filter([$prefs['domain_1'], $prefs['domain_2']]));

    // Shown on both the editable and the read-only version of the card.
    $PREF_WORDING = 'These answers shape the order offers are suggested to you. '
        . 'They do not reserve anything, do not filter anything out, and do not '
        . 'affect whether you are eligible. An offer you said you did not want '
        . 'still appears in your list and you can still apply to it - it simply '
        . 'sits lower down.';

    $PREF_LABELS = [
        'pay'       => ['required' => 'Must be paid', 'preferred' => 'Prefer paid',
                        'any' => 'No preference'],
        'work_mode' => ['onsite' => 'On-site', 'remote' => 'Remote',
                        'any' => 'No preference'],
        'setting'   => ['company' => 'A company', 'research' => 'A research group',
                        'any' => 'No preference'],
    ];
    ?>

    <div class="card">
        <h3>Identity</h3>
        <div class="field-row"><span>Matricola</span><span><?= htmlspecialchars($profile['matricola']) ?></span></div>
        <div class="field-row"><span>Program</span><span><?= htmlspecialchars($profile['program']) ?></span></div>
        <div class="field-row"><span>Enrollment year</span><span><?= htmlspecialchars($profile['enrollment_year']) ?></span></div>
        <p style="font-size:12px;color:var(--slate-light);margin-top:10px;">
            Identity fields are maintained by the registrar. Contact the coordinator's office for corrections.
        </p>
    </div>

    <div class="card">
        <h3>Academic record</h3>
        <div class="field-row"><span>Total CFU (verified)</span><span><?= (int)$profile['total_cfu'] ?></span></div>
        <?php if (empty($academicRecords)): ?>
            <p style="font-size:13px;color:var(--slate-light);margin-top:12px;">No exam records on file yet.</p>
        <?php else: ?>
            <table style="margin-top:12px;">
                <thead><tr><th>Exam</th><th>CFU</th><th>Grade</th><th>Date</th></tr></thead>
                <tbody>
                <?php foreach ($academicRecords as $r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r['exam_name']) ?></td>
                        <td><?= (int)$r['cfu'] ?></td>
                        <td><?= htmlspecialchars($r['grade'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($r['exam_date'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <p style="font-size:12px;color:var(--slate-light);margin-top:10px;">
            Academic records are entered and verified by the coordinator's office. Contact them if corrections are needed.
        </p>
    </div>

    <?php if (!empty($confirmBreaks)): ?>
        <div class="card form-narrow" style="border-left:3px solid var(--clay-red);">
            <h3 style="margin-top:0;">Check this before you save</h3>
            <p style="font-size:13px;color:var(--slate);margin:0 0 12px;">
                The change you just made would leave you short of the requirements on
                <strong><?= count($confirmBreaks) ?></strong>
                offer<?= count($confirmBreaks) === 1 ? '' : 's' ?> you have already
                applied to:
            </p>
            <ul style="font-size:13px;margin:0 0 12px;padding-left:20px;">
                <?php foreach ($confirmBreaks as $title => $needs): ?>
                    <li style="margin:6px 0;">
                        <strong><?= htmlspecialchars($title) ?></strong> — needs
                        <?= htmlspecialchars(implode(', ', array_unique($needs))) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p style="font-size:13px;color:var(--slate);margin:0;">
                <strong>Nothing has been saved yet.</strong> Your applications will
                not be withdrawn either way — they stay where they are, and they
                count again on their own if you put the skill back. Press
                <em>Save</em> below to go ahead, or change the skills back first.
            </p>
        </div>
    <?php endif; ?>

    <?php if ($canEdit): ?>
    <form method="POST" class="card form-narrow">
        <input type="hidden" name="section" value="profile">
        <?php if (!empty($confirmBreaks)): ?>
            <input type="hidden" name="confirm_skill_change" value="1">
        <?php endif; ?>
        <h3>Editable fields</h3>

        <label for="competency_description">Competency description</label>
        <textarea id="competency_description" name="competency_description" placeholder="Describe your background and interests. Recommendations use this text for semantic matching."><?= htmlspecialchars($profile['competency_description'] ?? '') ?></textarea>

        <label>My skills</label>
        <div class="skill-picker"
             data-endpoint="<?= BASE_URL ?>/includes/skill-search.php"
             data-input-name="skills"
             data-show-proficiency="true"
             data-show-importance="false"
             data-existing='<?= htmlspecialchars(json_encode($existingSkills)) ?>'>
        </div>

        <button type="submit" class="btn btn-primary" style="width:auto;margin-top:16px;">Save (updates recommendations)</button>
    </form>
    <script src="<?= BASE_URL ?>/assets/js/skill-picker.js"></script>

    <?php else: ?>
    <div class="card form-narrow">
        <h3>Editable fields</h3>
        <p style="font-size:13px;color:var(--slate-light);margin:0 0 18px;">
            Applications are closed. Your profile is view-only until the next cycle opens.
        </p>

        <label>Competency description</label>
        <?php if (trim((string)($profile['competency_description'] ?? '')) === ''): ?>
            <p style="font-size:13px;color:var(--slate-light);margin:0 0 18px;">Not filled in.</p>
        <?php else: ?>
            <p style="font-size:13px;white-space:pre-wrap;margin:0 0 18px;"><?= htmlspecialchars($profile['competency_description']) ?></p>
        <?php endif; ?>

        <label>My skills</label>
        <?php if (empty($existingSkills)): ?>
            <p style="font-size:13px;color:var(--slate-light);margin:0;">No skills on file.</p>
        <?php else: ?>
            <table style="margin-top:8px;">
                <thead><tr><th>Skill</th><th>Proficiency</th></tr></thead>
                <tbody>
                <?php foreach ($existingSkills as $s): ?>
                    <tr>
                        <td><?= htmlspecialchars($s['name']) ?></td>
                        <td><?= htmlspecialchars(ucfirst($s['proficiency'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($canEdit): ?>
    <form method="POST" class="card form-narrow" id="pref-form">
        <input type="hidden" name="section" value="preferences">
        <h3>What I am looking for</h3>

        <p style="font-size:13px;color:var(--slate);margin:0 0 20px;padding:10px 12px;
                  background:var(--amber-bg);border-radius:6px;">
            <?= htmlspecialchars($PREF_WORDING) ?>
        </p>

        <label>Pay</label>
        <div style="margin:0 0 18px;">
            <?php foreach ($PREF_LABELS['pay'] as $value => $text): ?>
                <label style="display:block;font-weight:400;margin:6px 0;">
                    <input type="radio" name="pref_pay" value="<?= $value ?>"
                           <?= $prefs['pay'] === $value ? 'checked' : '' ?>>
                    <?= htmlspecialchars($text) ?>
                </label>
            <?php endforeach; ?>
        </div>

        <label>Where the work happens</label>
        <div style="margin:0 0 10px;">
            <?php foreach ($PREF_LABELS['work_mode'] as $value => $text): ?>
                <label style="display:block;font-weight:400;margin:6px 0;">
                    <input type="radio" name="pref_work_mode" value="<?= $value ?>"
                           class="pref-mode"
                           <?= $prefs['work_mode'] === $value ? 'checked' : '' ?>>
                    <?= htmlspecialchars($text) ?>
                </label>
            <?php endforeach; ?>
        </div>

        <div id="pref-city-wrap" style="margin:0 0 18px;<?= $prefs['work_mode'] === 'onsite' ? '' : 'display:none;' ?>">
            <label for="pref_city" style="font-weight:400;">
                Preferred city
                <span style="color:var(--slate-light);">— optional</span>
            </label>
            <input type="text" id="pref_city" name="pref_city" maxlength="200"
                   placeholder="e.g. Messina"
                   value="<?= htmlspecialchars($prefs['preferred_city'] ?? '') ?>">
        </div>

        <label>Who you would work with</label>
        <div style="margin:0 0 18px;">
            <?php foreach ($PREF_LABELS['setting'] as $value => $text): ?>
                <label style="display:block;font-weight:400;margin:6px 0;">
                    <input type="radio" name="pref_setting" value="<?= $value ?>"
                           <?= $prefs['setting'] === $value ? 'checked' : '' ?>>
                    <?= htmlspecialchars($text) ?>
                </label>
            <?php endforeach; ?>
        </div>

        <label>
            Areas you are interested in
            <span style="font-weight:400;color:var(--slate-light);">— choose at most two</span>
        </label>
        <div style="margin:0 0 6px;">
            <?php foreach ($PREFERENCE_DOMAINS as $domain): ?>
                <label style="display:block;font-weight:400;margin:6px 0;">
                    <input type="checkbox" name="pref_domains[]" class="pref-domain"
                           value="<?= htmlspecialchars($domain) ?>"
                           <?= in_array($domain, $prefDomains, true) ? 'checked' : '' ?>>
                    <?= htmlspecialchars($domain) ?>
                </label>
            <?php endforeach; ?>
        </div>
        <p id="pref-domain-note" style="font-size:12px;color:var(--slate-light);margin:0 0 18px;">
            Pick none, one, or two. Picking none is the same as "no preference".
        </p>

        <button type="submit" class="btn btn-primary" style="width:auto;margin-top:4px;">
            Save preferences (updates recommendations)
        </button>
    </form>

    <script>
    // Two small conveniences, both of which the server re-checks anyway:
    // the city question only applies to on-site, and at most two areas.
    (function () {
        var wrap = document.getElementById('pref-city-wrap');
        document.querySelectorAll('.pref-mode').forEach(function (radio) {
            radio.addEventListener('change', function () {
                wrap.style.display = (radio.value === 'onsite' && radio.checked) ? '' : 'none';
            });
        });

        var boxes = Array.prototype.slice.call(document.querySelectorAll('.pref-domain'));
        var note = document.getElementById('pref-domain-note');
        function cap() {
            var picked = boxes.filter(function (b) { return b.checked; }).length;
            boxes.forEach(function (b) { b.disabled = (!b.checked && picked >= 2); });
            note.textContent = picked >= 2
                ? 'Two chosen. Clear one to pick a different area.'
                : 'Pick none, one, or two. Picking none is the same as "no preference".';
        }
        boxes.forEach(function (b) { b.addEventListener('change', cap); });
        cap();
    })();
    </script>

    <?php else: ?>
    <div class="card form-narrow">
        <h3>What I am looking for</h3>
        <p style="font-size:13px;color:var(--slate-light);margin:0 0 18px;">
            Applications are closed. Your preferences are view-only until the next
            cycle opens.
        </p>
        <div class="field-row"><span>Pay</span>
            <span><?= htmlspecialchars($PREF_LABELS['pay'][$prefs['pay']] ?? 'No preference') ?></span></div>
        <div class="field-row"><span>Where</span>
            <span><?= htmlspecialchars($PREF_LABELS['work_mode'][$prefs['work_mode']] ?? 'No preference') ?></span></div>
        <?php if ($prefs['work_mode'] === 'onsite' && !empty($prefs['preferred_city'])): ?>
            <div class="field-row"><span>Preferred city</span>
                <span><?= htmlspecialchars($prefs['preferred_city']) ?></span></div>
        <?php endif; ?>
        <div class="field-row"><span>With</span>
            <span><?= htmlspecialchars($PREF_LABELS['setting'][$prefs['setting']] ?? 'No preference') ?></span></div>
        <div class="field-row"><span>Areas</span>
            <span><?= $prefDomains ? htmlspecialchars(implode(' · ', $prefDomains)) : 'No preference' ?></span></div>
        <p style="font-size:12px;color:var(--slate-light);margin:14px 0 0;">
            <?= htmlspecialchars($PREF_WORDING) ?>
        </p>
    </div>
    <?php endif; ?>

<?php elseif ($user['role'] === 'professor'): ?>
    <?php
    $existingSkills = [];
    $stmt = $db->prepare(
        "SELECT ps.skill_id AS id, s.name, ps.proficiency
         FROM professor_skills ps JOIN skills s ON s.id = ps.skill_id
         WHERE ps.professor_id = ?"
    );
    $stmt->execute([$profile['id']]);
    $existingSkills = $stmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <form method="POST" class="card form-narrow">
        <label for="department">Department</label>
        <input type="text" id="department" name="department" value="<?= htmlspecialchars($profile['department']) ?>">

        <label for="expertise_description">Expertise description</label>
        <textarea id="expertise_description" name="expertise_description"><?= htmlspecialchars($profile['expertise_description'] ?? '') ?></textarea>

        <label for="supervision_capacity">Supervision capacity</label>
        <input type="number" id="supervision_capacity" name="supervision_capacity" value="<?= (int)$profile['supervision_capacity'] ?>">

        <label>Areas of expertise</label>
        <div class="skill-picker"
             data-endpoint="<?= BASE_URL ?>/includes/skill-search.php"
             data-input-name="skills"
             data-show-proficiency="true"
             data-show-importance="false"
             data-existing='<?= htmlspecialchars(json_encode($existingSkills)) ?>'>
        </div>

        <button type="submit" class="btn btn-primary" style="width:auto;margin-top:16px;">Save</button>
    </form>
    <script src="<?= BASE_URL ?>/assets/js/skill-picker.js"></script>

<?php elseif ($user['role'] === 'company'): ?>
    <form method="POST" class="card form-narrow">
        <label for="company_name">Company name</label>
        <input type="text" id="company_name" name="company_name" value="<?= htmlspecialchars($profile['company_name']) ?>">

        <label for="industry">Industry</label>
        <input type="text" id="industry" name="industry" value="<?= htmlspecialchars($profile['industry'] ?? '') ?>">

        <label for="website">Website</label>
        <input type="text" id="website" name="website" value="<?= htmlspecialchars($profile['website'] ?? '') ?>">

        <label for="description">Description</label>
        <textarea id="description" name="description"><?= htmlspecialchars($profile['description'] ?? '') ?></textarea>

        <button type="submit" class="btn btn-primary" style="width:auto;margin-top:16px;">Save</button>
    </form>

<?php else: ?>
    <div class="card form-narrow">
        <div class="field-row"><span>Department</span><span><?= htmlspecialchars($profile['department']) ?></span></div>
    </div>
<?php endif; ?>

<?php require 'includes/footer.php'; ?>