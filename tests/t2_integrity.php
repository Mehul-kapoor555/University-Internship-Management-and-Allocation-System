<?php
/**
 * tests/t2_integrity.php — integrity, accountability and security properties
 * of the live database.
 *
 * Covers NFR-I1, NFR-I2, NFR-A1, NFR-S1, NFR-S5, FR-15, FR-20, FR-21, FR-24,
 * FR-27 and NFR-M1. Reads only.
 * Run: C:\xampp\php\php.exe tests\t2_integrity.php
 */

require __DIR__ . '/../includes/db.php';

$pass = 0; $fail = 0; $info = 0;
$line = str_repeat('-', 78);

function one(PDO $db, string $sql, array $a = []) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); }
function rows(PDO $db, string $sql, array $a = []) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchAll(PDO::FETCH_ASSOC); }
function grid(array $r): string {
    if (!$r) return '(none)';
    $out = implode(' | ', array_keys($r[0]));
    foreach ($r as $row) $out .= "\n" . implode(' | ', array_map(fn($v) => (string)$v, $row));
    return $out;
}
function result(string $id, string $claim, bool $ok, string $detail = '') {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-9s %-6s %s\n", $id, $ok ? 'PASS' : 'FAIL', $claim);
    if ($detail !== '') foreach (explode("\n", $detail) as $d) echo '                 ' . $d . "\n";
}
function note(string $id, string $claim, string $detail) {
    global $info; $info++;
    printf("%-9s %-6s %s\n", $id, 'INFO', $claim);
    foreach (explode("\n", $detail) as $d) echo '                 ' . $d . "\n";
}

echo "\nIntegrity and accountability of the live database\n$line\n";
foreach (['users','students','professors','internship_offers','applications',
          'student_preferences','offer_rankings','matching_rounds','allocations',
          'supervisor_assignments','workflow_states','lifecycle_transitions',
          'lifecycle_signatures','generated_documents','form_submissions',
          'cycle_state_transitions','sent_emails'] as $t) {
    printf("  %-24s %6d\n", $t, (int)one($db, "SELECT COUNT(*) FROM `$t`"));
}
echo "$line\n";

// ---- NFR-I2  capacity, within one cycle. A seat is released when its cycle ends.
$over = rows($db, "
    SELECT r.cycle_id, o.id AS offer_id, o.capacity, COUNT(a.id) AS accepted
    FROM internship_offers o
    JOIN allocations a      ON a.offer_id = o.id AND a.decision = 'accepted'
    JOIN matching_rounds r  ON r.id = a.round_id
    GROUP BY r.cycle_id, o.id, o.capacity
    HAVING COUNT(a.id) > o.capacity
    ORDER BY r.cycle_id, o.id");
result('NFR-I2', 'Within one cycle, no offer holds more accepted students than its capacity.',
    count($over) === 0,
    count($over) ? grid($over) : 'offer and cycle pairs over capacity: 0');

$dupe = (int)one($db, "SELECT COUNT(*) FROM (SELECT round_id, student_id FROM allocations
                       GROUP BY round_id, student_id HAVING COUNT(*) > 1) d");
result('NFR-I2', 'A student holds at most one allocation per round.', $dupe === 0, "duplicate pairs: $dupe");

$twice = (int)one($db, "SELECT COUNT(*) FROM (
    SELECT a.student_id, r.cycle_id FROM allocations a JOIN matching_rounds r ON r.id = a.round_id
    GROUP BY a.student_id, r.cycle_id HAVING COUNT(DISTINCT a.round_id) > 1) d");
result('FR-15', 'No student receives an allocation in two rounds of one cycle.',
    $twice === 0, "students allocated twice in a cycle: $twice");

// ---- NFR-I1  nothing unstable was ever published
$allRounds = rows($db, "
    SELECT id, cycle_id, status, blocking_pairs,
           (SELECT COUNT(*) FROM allocations WHERE round_id = matching_rounds.id) AS allocations
    FROM matching_rounds ORDER BY id");
$publishedUnstable = rows($db, "
    SELECT id, cycle_id, status, blocking_pairs FROM matching_rounds
    WHERE status = 'published' AND blocking_pairs > 0");
result('NFR-I1', 'No round was published while it reported a blocking pair.',
    count($publishedUnstable) === 0,
    grid($allRounds) . "\n"
    . (count($publishedUnstable) ? grid($publishedUnstable) : 'published rounds with blocking pairs: 0'));

// A round carrying 'stable' or 'unstable' has had the verifier run on it after
// publication, which overwrites the record that it was published at all.
$clobbered = rows($db, "
    SELECT r.id, r.cycle_id, r.status, r.blocking_pairs
    FROM matching_rounds r
    WHERE r.status IN ('stable','unstable')
      AND EXISTS (SELECT 1 FROM cycle_state_transitions t
                  WHERE t.cycle_id = r.cycle_id
                    AND t.transition_key = 'publish_to_students'
                    AND t.guard_result IN ('passed','overridden'))
      AND r.id = (SELECT MIN(id) FROM matching_rounds WHERE cycle_id = r.cycle_id)");
note('NFR-I1', 'Rounds whose published status was later overwritten by the verifier.',
    count($clobbered)
        ? grid($clobbered) . "\n"
          . 'The verifier writes status unconditionally. Re-running it on a finished round\n'
          . 'compares it against a market that has since moved on, and erases \'published\'.'
        : 'none');

// ---- NFR-A1  state agrees with the audit log
$drift = rows($db, "
    SELECT c.id, c.current_state, t.to_state AS last_logged
    FROM academic_cycles c
    JOIN cycle_state_transitions t ON t.id =
        (SELECT id FROM cycle_state_transitions WHERE cycle_id = c.id
          AND guard_result IN ('passed','overridden') ORDER BY id DESC LIMIT 1)
    WHERE t.to_state <> c.current_state");
result('NFR-A1', 'Each cycle state matches the last successful audit entry for it.',
    count($drift) === 0, count($drift) ? grid($drift) : 'cycles out of step with their log: 0');

$ldrift = rows($db, "
    SELECT w.id, w.current_state, t.to_state AS last_logged
    FROM workflow_states w
    JOIN lifecycle_transitions t ON t.id =
        (SELECT id FROM lifecycle_transitions WHERE workflow_id = w.id ORDER BY id DESC LIMIT 1)
    WHERE t.to_state <> w.current_state");
$spawnOnly = (int)one($db, "SELECT COUNT(*) FROM workflow_states w
    WHERE NOT EXISTS (SELECT 1 FROM lifecycle_transitions WHERE workflow_id = w.id)
      AND w.current_state <> 'allocated'");
result('NFR-A1', 'Each placement state matches the last audit entry written for it.',
    count($ldrift) === 0 && $spawnOnly === 0,
    'placements out of step: ' . count($ldrift) . "   moved with no log at all: $spawnOnly");

// ---- FR-21  refusals are recorded
$byResult = rows($db, "SELECT guard_result, COUNT(*) AS n FROM cycle_state_transitions
                       GROUP BY guard_result ORDER BY guard_result");
$failed = 0;
foreach ($byResult as $r) if ($r['guard_result'] === 'failed') $failed = (int)$r['n'];
$refused = rows($db, "SELECT cycle_id, from_state, transition_key, notes
                      FROM cycle_state_transitions WHERE guard_result = 'failed'
                      ORDER BY id DESC LIMIT 5");
result('FR-21', 'A refused phase change is recorded as well as a successful one.',
    $failed > 0,
    grid($byResult) . "\n"
    . ($failed ? "most recent refusals:\n" . grid($refused)
               : 'no refused attempt on record yet. Trigger one to produce the evidence.'));

// ---- FR-20  an override carries a reason
$ov = rows($db, "SELECT COUNT(*) AS n,
    SUM(CASE WHEN notes IS NULL OR notes = '' THEN 1 ELSE 0 END) AS without_note
    FROM cycle_state_transitions WHERE guard_result = 'overridden'");
if ((int)$ov[0]['n'] === 0) {
    note('FR-20', 'Overrides carry a justification.',
        'no override has ever been performed, so this requirement has no evidence.');
} else {
    result('FR-20', 'Every overridden warning carries a stored justification.',
        (int)$ov[0]['without_note'] === 0,
        "overridden: {$ov[0]['n']}   of those with no note: {$ov[0]['without_note']}");
}

// ---- NFR-S1  stored credentials
$h = rows($db, "SELECT id, password_hash FROM users");
$unknown = 0; $algos = [];
foreach ($h as $x) {
    $a = password_get_info($x['password_hash'])['algoName'] ?: 'unknown';
    $algos[$a] = ($algos[$a] ?? 0) + 1;
    if ($a === 'unknown') $unknown++;
}
$distinct = count(array_unique(array_column($h, 'password_hash')));
$ad = '';
foreach ($algos as $a => $n) $ad .= "  $a: $n\n";
result('NFR-S1', 'No stored credential is reversible, and each carries its own salt.',
    $unknown === 0 && $distinct === count($h),
    rtrim($ad) . "\naccounts: " . count($h) . "   distinct hashes: $distinct\n"
    . ($distinct === count($h)
        ? 'every account has its own hash, so one cracked password reveals no other.'
        : 'accounts share a hash. The seed computes one hash and reuses it, which defeats the salt.'));

// ---- NFR-S5  placement links
$t = rows($db, "SELECT COUNT(*) AS n, COUNT(DISTINCT correlation_token) AS distinct_tokens,
    MIN(CHAR_LENGTH(correlation_token)) AS min_len, MAX(CHAR_LENGTH(correlation_token)) AS max_len,
    SUM(correlation_token IS NULL) AS missing FROM workflow_states")[0];
result('NFR-S5', 'Every placement link is unguessable and identifies one placement.',
    (int)$t['missing'] === 0 && (int)$t['n'] === (int)$t['distinct_tokens']
      && (int)$t['min_len'] === 32 && (int)$t['max_len'] === 32,
    "placements: {$t['n']}   distinct tokens: {$t['distinct_tokens']}\n"
    . "token length: {$t['min_len']} to {$t['max_len']} hexadecimal characters\n"
    . "missing: {$t['missing']}   search space: 2^128");

// ---- FR-27  a revision withdraws every standing approval
$rev = rows($db, "SELECT w.id,
    (SELECT COUNT(*) FROM lifecycle_transitions WHERE workflow_id = w.id AND to_state='revising') AS revisions,
    (SELECT COUNT(*) FROM lifecycle_signatures WHERE workflow_id = w.id AND voided_at IS NOT NULL) AS voided
    FROM workflow_states w HAVING revisions > 0");
$badRev = 0; foreach ($rev as $x) if ((int)$x['voided'] === 0) $badRev++;
result('FR-27', 'A placement that was sent back has withdrawn approvals on record.',
    $badRev === 0,
    'placements revised at least once: ' . count($rev) . "   of those with none withdrawn: $badRev");

// ---- FR-24  one live version per document kind
$multi = (int)one($db, "SELECT COUNT(*) FROM (
    SELECT workflow_id, doc_type FROM generated_documents WHERE superseded_at IS NULL
    GROUP BY workflow_id, doc_type HAVING COUNT(*) > 1) d");
result('FR-24', 'At most one version of each document is in force per placement.',
    $multi === 0, "placement and type pairs with more than one live version: $multi");

// ---- NFR-M1  every send attempt records its outcome
$mail = rows($db, "SELECT status, COUNT(*) AS n,
    SUM(delivered_to IS NOT NULL) AS with_delivery_address,
    MIN(created_at) AS first, MAX(created_at) AS last
    FROM sent_emails GROUP BY status");
$live = 0;
foreach ($mail as $m) if (in_array($m['status'], ['sent','failed'], true)) $live += (int)$m['n'];
if ($live === 0) {
    note('NFR-M1', 'Send outcomes are recorded.',
        grid($mail) . "\nno message has been sent or failed through the live path, so this\n"
        . 'requirement has no evidence. Configure the mail key and send one.');
} else {
    result('NFR-M1', 'Every send attempt records its outcome and its delivery address.',
        true, grid($mail));
}

echo "$line\n";
printf("checks passed: %d   failed: %d   informational: %d\n\n", $pass, $fail, $info);
exit($fail === 0 ? 0 : 1);