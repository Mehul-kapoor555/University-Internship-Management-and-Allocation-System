<?php
/**
 * tests/t6_webhook.php — a submission is acted on only when it proves both its
 * origin and the placement it concerns.
 *
 * Covers NFR-S4 and FR-31. Four posts to the live endpoint:
 *   wrong secret        -> 401, nothing recorded
 *   unknown placement   -> 404, nothing recorded
 *   unknown form kind   -> 400, nothing recorded
 *   all three correct   -> 200, one row recorded
 *
 * The last one writes a submission row, which is the proof that it was
 * accepted. Apache must be running.
 *
 * Usage: C:\xampp\php\php.exe tests\t6_webhook.php [url]
 */

require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/webhook_config.php';

$url  = $argv[1] ?? 'http://localhost' . BASE_URL . '/form-receiver.php';
$line = str_repeat('-', 78);
$pass = 0; $fail = 0;

$wf = $db->query("
    SELECT id, correlation_token, current_state
    FROM workflow_states ORDER BY id DESC LIMIT 1
")->fetch();
if (!$wf) { echo "No placement to test against.\n"; exit(1); }

function post(string $url, array $body): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $out  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_errno($ch) ? curl_error($ch) : null;
    curl_close($ch);
    return [$code, $out, $err];
}
function countRows(PDO $db, int $wfId): int {
    $s = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE workflow_id = ?");
    $s->execute([$wfId]);
    return (int)$s->fetchColumn();
}
function check(string $label, int $got, int $want, int $before, int $after, bool $expectRow) {
    global $pass, $fail;
    $wrote = $after - $before;
    $ok = ($got === $want) && ($expectRow ? $wrote === 1 : $wrote === 0);
    $ok ? $pass++ : $fail++;
    printf("%-9s %-6s %s\n", 'NFR-S4', $ok ? 'PASS' : 'FAIL', $label);
    printf("                 status %d (expected %d)   rows written %d (expected %d)\n",
        $got, $want, $wrote, $expectRow ? 1 : 0);
}

$wfId = (int)$wf['id'];
echo "\nWebhook authentication and correlation\n$line\n";
echo "endpoint:  $url\n";
echo "placement: $wfId, currently in {$wf['current_state']}\n$line\n";

$answers = ['q_overall' => '4', '_via' => 'automated test'];

$b = countRows($db, $wfId);
[$c, $out, $e] = post($url, ['secret' => 'not-the-secret', 'token' => $wf['correlation_token'],
                             'kind' => 'company_evaluation', 'answers' => $answers]);
if ($e) { echo "  curl error: $e\n"; exit(1); }
check('A submission with the wrong secret is refused.', $c, 401, $b, countRows($db, $wfId), false);

$b = countRows($db, $wfId);
[$c] = post($url, ['secret' => WEBHOOK_SECRET, 'token' => str_repeat('0', 32),
                   'kind' => 'company_evaluation', 'answers' => $answers]);
check('A submission naming no known placement is refused.', $c, 404, $b, countRows($db, $wfId), false);

$b = countRows($db, $wfId);
[$c] = post($url, ['secret' => WEBHOOK_SECRET, 'token' => $wf['correlation_token'],
                   'kind' => 'not_a_real_form', 'answers' => $answers]);
check('A submission of an unknown kind is refused.', $c, 400, $b, countRows($db, $wfId), false);

$b = countRows($db, $wfId);
[$c, $out] = post($url, ['secret' => WEBHOOK_SECRET, 'token' => $wf['correlation_token'],
                         'kind' => 'company_evaluation',
                         'submitted_by' => 'Automated test', 'answers' => $answers]);
check('A submission proving both its origin and its placement is accepted.',
      $c, 200, $b, countRows($db, $wfId), true);
echo "                 response: " . trim((string)$out) . "\n";

$log = __DIR__ . '/../storage/webhook.log';
echo "$line\n";
if (is_file($log)) {
    $lines = array_slice(array_filter(explode("\n", file_get_contents($log))), -4);
    echo "storage/webhook.log, last four entries:\n";
    foreach ($lines as $l) echo '  ' . $l . "\n";
} else {
    echo "storage/webhook.log was not written.\n";
}

echo "$line\n";
printf("checks passed: %d   failed: %d\n\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);