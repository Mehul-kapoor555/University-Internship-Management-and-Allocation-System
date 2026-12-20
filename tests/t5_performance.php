<?php
/**
 * tests/t5_performance.php — wall clock timings.
 *
 * Covers NFR-P1 (one matching round under 5s), NFR-P2 (scoring the cohort
 * under 60s including the model load) and NFR-P3 (any document under 3s).
 *
 * Usage:
 *   C:\xampp\php\php.exe tests\t5_performance.php <cycle-id>
 *   C:\xampp\php\php.exe tests\t5_performance.php <cycle-id> --full
 *
 * Without --full it runs only the parts that write nothing of consequence:
 * scoring, the optimiser in dry-run, and document generation.
 *
 * With --full it also runs the matcher ten times against the cycle given.
 * The matcher writes a round each time. Run it on a cycle sitting in
 * MATCHING_RUNNING, where re-running replaces the round rather than adding
 * one, and discard the rounds afterwards.
 */

require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/engine_runner.php';
require __DIR__ . '/../includes/PdfGenerator.php';
require __DIR__ . '/../includes/LifecycleStateMachine.php';

$cycleId = (int)($argv[1] ?? 0);
$full    = in_array('--full', $argv, true);
$line    = str_repeat('-', 78);

if ($cycleId <= 0) {
    echo "Usage: php tests\\t5_performance.php <cycle-id> [--full]\n";
    exit(1);
}

function stats(array $ms): array {
    sort($ms);
    $n = count($ms);
    return [
        'runs' => $n,
        'min'  => $ms[0],
        'mean' => (int)round(array_sum($ms) / $n),
        'max'  => $ms[$n - 1],
    ];
}
function report(string $id, string $what, array $ms, int $limitMs) {
    $s = stats($ms);
    $ok = $s['max'] <= $limitMs;
    printf("%-9s %-6s %s\n", $id, $ok ? 'PASS' : 'FAIL', $what);
    printf("                 runs %d   min %d ms   mean %d ms   max %d ms   limit %d ms\n",
        $s['runs'], $s['min'], $s['mean'], $s['max'], $limitMs);
    printf("                 all runs: %s\n", implode(', ', $ms));
    return $ok;
}

echo "\nWall clock timings, cycle $cycleId\n$line\n";
echo "Every engine call starts a new Python process and loads the sentence model\n";
echo "from the local cache, so that cost is inside every figure below.\n$line\n";

$pass = 0; $fail = 0;

// ---------------------------------------------------------- NFR-P2 scoring
$studentIds = array_column($db->query("SELECT id FROM students ORDER BY id")->fetchAll(), 'id');
$offerIds   = array_column($db->query("SELECT id FROM internship_offers ORDER BY id")->fetchAll(), 'id');

echo "cohort: " . count($studentIds) . " students, " . count($offerIds) . " offers\n$line\n";

$r = EngineRunner::run('recommendation', ['student-ids' => implode(',', $studentIds)]);
$recMs = [$r['duration_ms']];
if (!$r['success']) echo "                 engine error: {$r['error']}\n";
report('NFR-P2', 'Scoring every student against every open offer.', $recMs, 60000) ? $pass++ : $fail++;

$r = EngineRunner::run('applicant_ranking', ['offer-ids' => implode(',', $offerIds)]);
$rankMs = [$r['duration_ms']];
if (!$r['success']) echo "                 engine error: {$r['error']}\n";
report('NFR-P2', 'Ranking every applicant of every offer.', $rankMs, 60000) ? $pass++ : $fail++;

// ------------------------------------------------- tutor allocation, dry run
$optMs = [];
for ($i = 0; $i < 3; $i++) {
    $r = EngineRunner::run('supervisor_optimizer', ['cycle-id' => $cycleId, 'dry-run' => '1']);
    $optMs[] = $r['duration_ms'];
    if (!$r['success']) { echo "                 engine error: {$r['error']}\n"; break; }
}
if ($optMs) { report('NFR-P2', 'Proposing a tutor for every placement (dry run).', $optMs, 60000) ? $pass++ : $fail++; }

// ---------------------------------------------------------- NFR-P3 documents
echo "$line\n";
$life = new LifecycleStateMachine($db);
$wf = $db->query("SELECT id FROM workflow_states ORDER BY id LIMIT 1")->fetch();
$closed = $db->query("SELECT id FROM workflow_states WHERE current_state='closed' ORDER BY id LIMIT 1")->fetch();

if ($wf) {
    $ms = [];
    for ($i = 0; $i < 5; $i++) {
        $t0 = microtime(true);
        $life->rebuildAgreement((int)$wf['id']);
        $ms[] = (int)round((microtime(true) - $t0) * 1000);
    }
    report('NFR-P3', 'Producing the placement agreement, approvals stamped on.', $ms, 3000) ? $pass++ : $fail++;
}

if ($closed) {
    $ms = [];
    for ($i = 0; $i < 5; $i++) {
        $t0 = microtime(true);
        PdfGenerator::completionCertificate($db, (int)$closed['id']);
        $ms[] = (int)round((microtime(true) - $t0) * 1000);
    }
    report('NFR-P3', 'Producing the completion certificate (landscape).', $ms, 3000) ? $pass++ : $fail++;
}

$ms = [];
for ($i = 0; $i < 5; $i++) {
    $t0 = microtime(true);
    PdfGenerator::fromHtml(
        PdfGenerator::simpleNotice('Revision Requested', '<p>Timing sample.</p>'),
        'timing_sample'
    );
    $ms[] = (int)round((microtime(true) - $t0) * 1000);
}
report('NFR-P3', 'Producing a one page notice.', $ms, 3000) ? $pass++ : $fail++;

// ---------------------------------------------------------- NFR-P1 matching
echo "$line\n";
if (!$full) {
    echo "NFR-P1    SKIP   Matching not timed. Re-run with --full on a cycle in\n";
    echo "                 MATCHING_RUNNING to measure it.\n";
} else {
    $ms = [];
    for ($i = 0; $i < 10; $i++) {
        $r = EngineRunner::run('matching', ['cycle-id' => $cycleId]);
        $ms[] = $r['duration_ms'];
        if (!$r['success']) { echo "                 engine error: {$r['error']}\n"; break; }
    }
    if ($ms) { report('NFR-P1', 'Resolving one matching round over the cohort.', $ms, 5000) ? $pass++ : $fail++; }

    $round = $db->query("SELECT id FROM matching_rounds ORDER BY id DESC LIMIT 1")->fetch();
    if ($round) {
        $vms = [];
        for ($i = 0; $i < 5; $i++) {
            $r = EngineRunner::run('stability_verifier', ['round-id' => (int)$round['id']]);
            $vms[] = $r['duration_ms'];
        }
        report('NFR-P1', 'Verifying one round for blocking pairs.', $vms, 5000) ? $pass++ : $fail++;
    }
}

echo "$line\n";
printf("checks passed: %d   failed: %d\n\n", $pass, $fail);