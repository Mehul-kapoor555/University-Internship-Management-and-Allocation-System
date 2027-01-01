<?php
/*
 * One applicant, seen by the poster whose offer they applied to.
 *
 * Everything that used to crowd the Applicants list lives here instead: the
 * four scoring signals, the cover letter, the skills and the exam record. The
 * list had to become small enough to drag comfortably, and this is where the
 * detail went.
 *
 * Access is doubly scoped. The offer must belong to this poster, AND the
 * student must have applied to it in this cycle. Without both checks a poster
 * could read any student in the system by editing the numbers in the address
 * bar.
 */
require '../includes/db.php';
require '../includes/auth.php';
requireRole(['professor']);

$user = currentUser();
$activePage = 'applicants';

$studentId = (int)($_GET['student_id'] ?? 0);
$offerId   = (int)($_GET['offer_id'] ?? 0);
$cycleId   = activeCycleId($db);

$stmt = $db->prepare("
    SELECT s.id, s.matricola, s.program, s.enrollment_year, s.total_cfu,
           s.competency_description,
           u.first_name, u.last_name, u.email,
           a.id AS application_id, a.status, a.applied_at, a.cover_letter,
           o.title AS offer_title,
           ar.final_score, ar.semantic_score, ar.skill_depth_score,
           ar.academic_affinity_score, ar.distinctiveness_score, ar.explanation
    FROM students s
    JOIN users u ON u.id = s.user_id
    JOIN applications a ON a.student_id = s.id AND a.offer_id = ? AND a.cycle_id = ?
    JOIN internship_offers o ON o.id = a.offer_id AND o.posted_by_user_id = ?
    LEFT JOIN applicant_rankings ar ON ar.offer_id = a.offer_id AND ar.student_id = s.id
    WHERE s.id = ?
");
$stmt->execute([$offerId, $cycleId, $user['id'], $studentId]);
$app = $stmt->fetch();

if (!$app) {
    require '../includes/header.php';
    echo '<div class="page-header"><h1>Applicant not found</h1></div>';
    echo '<div class="card empty-state"><p>No such applicant on one of your offers.</p>';
    echo '<p><a href="' . BASE_URL . '/professor/applicants.php">Back to applicants</a></p></div>';
    require '../includes/footer.php';
    exit;
}

$stmt = $db->prepare("
    SELECT sk.name, ss.proficiency
    FROM student_skills ss JOIN skills sk ON sk.id = ss.skill_id
    WHERE ss.student_id = ? ORDER BY sk.name
");
$stmt->execute([$studentId]);
$skills = $stmt->fetchAll();

$stmt = $db->prepare("
    SELECT exam_name, cfu, grade, exam_date
    FROM academic_records
    WHERE student_id = ? AND verified_by_user_id IS NOT NULL
    ORDER BY exam_date DESC, exam_name ASC
");
$stmt->execute([$studentId]);
$exams = $stmt->fetchAll();

$scorePct = $app['final_score'] !== null ? round((float)$app['final_score'] * 100) : null;

require '../includes/header.php';
?>

<div class="page-header">
    <h1><?= htmlspecialchars($app['first_name'] . ' ' . $app['last_name']) ?></h1>
    <p>
        Applied to <strong><?= htmlspecialchars($app['offer_title']) ?></strong>
        on <?= htmlspecialchars(date('d M Y', strtotime($app['applied_at']))) ?>
        <span class="badge badge-<?= $app['status'] ?>" style="margin-left:6px;">
            <?= htmlspecialchars($app['status']) ?>
        </span>
    </p>
</div>

<p style="margin:-12px 0 20px;">
    <a href="<?= BASE_URL ?>/professor/applicants.php?offer_id=<?= $offerId ?>">&larr; Back to applicants</a>
</p>

<div class="card">
    <h3 style="margin-top:0;">Student</h3>
    <div class="field-row"><span>Matricola</span><span><?= htmlspecialchars($app['matricola']) ?></span></div>
    <div class="field-row"><span>Programme</span><span><?= htmlspecialchars($app['program']) ?></span></div>
    <div class="field-row"><span>Enrolled</span><span><?= (int)$app['enrollment_year'] ?></span></div>
    <div class="field-row"><span>Credits</span><span><?= (int)$app['total_cfu'] ?> CFU</span></div>
    <div class="field-row"><span>Email</span><span><?= htmlspecialchars($app['email']) ?></span></div>
</div>

<?php if ($scorePct !== null): ?>
<div class="card">
    <h3 style="margin-top:0;">Fit for this offer — <?= $scorePct ?>%</h3>
    <p style="font-size:13px;color:var(--slate);margin:0 0 16px;">
        <?= htmlspecialchars($app['explanation']) ?>
    </p>
    <div class="rec-signals">
        <?php
        foreach ([
            ['Semantic fit',      'semantic_score'],
            ['Skill depth',       'skill_depth_score'],
            ['Academic affinity', 'academic_affinity_score'],
            ['Distinctiveness',   'distinctiveness_score'],
        ] as [$label, $col]):
            $pct = round((float)$app[$col] * 100);
        ?>
            <div class="signal">
                <div class="signal-label"><?= $label ?></div>
                <div class="signal-bar"><div class="signal-bar-fill" style="width: <?= $pct ?>%;"></div></div>
                <div class="signal-value"><?= $pct ?>%</div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <h3 style="margin-top:0;">In their own words</h3>
    <?php if (trim((string)$app['competency_description']) === ''): ?>
        <p style="font-size:13px;color:var(--slate-light);margin:0;">Nothing written yet.</p>
    <?php else: ?>
        <p style="font-size:13px;white-space:pre-wrap;margin:0;"><?= htmlspecialchars($app['competency_description']) ?></p>
    <?php endif; ?>
</div>

<?php if (!empty($app['cover_letter'])): ?>
<div class="card">
    <h3 style="margin-top:0;">Cover letter</h3>
    <p style="font-size:13px;white-space:pre-wrap;margin:0;"><?= htmlspecialchars($app['cover_letter']) ?></p>
</div>
<?php endif; ?>

<div class="card">
    <h3 style="margin-top:0;">Skills</h3>
    <?php if (!$skills): ?>
        <p style="font-size:13px;color:var(--slate-light);margin:0;">No skills on file.</p>
    <?php else: ?>
        <?php foreach ($skills as $s): ?>
            <div class="field-row">
                <span><?= htmlspecialchars($s['name']) ?></span>
                <span><?= htmlspecialchars(ucfirst($s['proficiency'])) ?></span>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h3 style="margin-top:0;">Exams</h3>
    <?php if (!$exams): ?>
        <p style="font-size:13px;color:var(--slate-light);margin:0;">No verified exams on file.</p>
    <?php else: ?>
        <table>
            <thead><tr><th>Exam</th><th>CFU</th><th>Grade</th><th>Date</th></tr></thead>
            <tbody>
            <?php foreach ($exams as $e): ?>
                <tr>
                    <td><?= htmlspecialchars($e['exam_name']) ?></td>
                    <td><?= (int)$e['cfu'] ?></td>
                    <td><?= htmlspecialchars($e['grade']) ?></td>
                    <td><?= $e['exam_date'] ? htmlspecialchars(date('d M Y', strtotime($e['exam_date']))) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require '../includes/footer.php'; ?>
