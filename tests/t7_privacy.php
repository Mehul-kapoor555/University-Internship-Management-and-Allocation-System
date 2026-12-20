<?php
/**
 * tests/t7_privacy.php — one user cannot reach another user's material.
 *
 * Covers NFR-V1, NFR-V2, the second half of NFR-S3, and the document guard
 * added after storage/ was found to be open to anyone.
 *
 * Signs in over HTTP with a cookie jar per account, exactly as a browser does,
 * and then asks for things that account is not entitled to. Apache must be
 * running, and the seeded password must still be the one below.
 *
 * Documents are checked against their STORED FORMAT rather than assumed to be
 * PDFs. Early agreements were written as HTML, because the renderer was not
 * installed when they were produced and the generator degrades to HTML rather
 * than failing. Both are real documents and both must be protected.
 *
 * Run: C:\xampp\php\php.exe tests\t7_privacy.php
 */

require __DIR__ . '/../includes/db.php';

const PW = '123';
$base = 'http://localhost' . BASE_URL;
$line = str_repeat('-', 78);
$pass = 0; $fail = 0;

function http(string $url, ?string $jar = null, ?array $post = null): array {
    $ch = curl_init($url);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30];
    if ($jar) { $opt[CURLOPT_COOKIEJAR] = $jar; $opt[CURLOPT_COOKIEFILE] = $jar; }
    if ($post !== null) { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $opt);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_errno($ch) ? curl_error($ch) : null;
    curl_close($ch);
    return [$code, (string)$body, $err];
}

function signIn(string $base, string $email, string $jar): bool {
    @unlink($jar);
    $ch = curl_init($base . '/login.php');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['email' => $email, 'password' => PW]),
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
    ]);
    $out = (string)curl_exec($ch);
    curl_close($ch);
    return stripos($out, 'logout') !== false;
}

function check(string $id, string $claim, bool $ok, string $detail) {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-9s %-6s %s\n", $id, $ok ? 'PASS' : 'FAIL', $claim);
    foreach (explode("\n", $detail) as $d) echo '                 ' . $d . "\n";
}

/** Does this body look like the format the database says it is? */
function looksRight(string $body, string $format): bool {
    if ($body === '') return false;
    return $format === 'html'
        ? (bool)preg_match('/<\s*(!doctype|html|body|table|div)/i', $body)
        : strncmp($body, '%PDF-', 5) === 0;
}
function looksLikeDocument(string $body): bool {
    return looksRight($body, 'pdf') || looksRight($body, 'html');
}

// ---------------------------------------------------------------- the cast
$docs = $db->query("
    SELECT g.id AS doc_id, g.file_path, g.doc_type, g.format,
           w.id AS wf_id, s.user_id AS student_user_id,
           u.email AS student_email, o.posted_by_user_id
    FROM generated_documents g
    JOIN workflow_states w   ON w.id = g.workflow_id
    JOIN allocations a       ON a.id = w.allocation_id
    JOIN students s          ON s.id = a.student_id
    JOIN users u             ON u.id = s.user_id
    JOIN internship_offers o ON o.id = a.offer_id
    WHERE g.superseded_at IS NULL
    ORDER BY g.id
")->fetchAll();

$a = $docs[0] ?? null;
$b = null;
foreach ($docs as $d) {
    if ($a && $d['student_user_id'] !== $a['student_user_id']) { $b = $d; break; }
}
if (!$a || !$b) { echo "Need two placements belonging to different students, each with a document.\n"; exit(1); }

$o = $db->prepare("
    SELECT email FROM users
    WHERE role IN ('company','professor') AND is_active = 1 AND id <> ?
      AND id NOT IN (
            SELECT pr.user_id FROM supervisor_assignments sa
            JOIN professors pr ON pr.id = sa.professor_id
            JOIN workflow_states w2 ON w2.allocation_id = sa.allocation_id
            WHERE w2.id = ? AND pr.user_id IS NOT NULL)
    LIMIT 1");
$o->execute([(int)$a['posted_by_user_id'], (int)$a['wf_id']]);
$outsiderEmail = $o->fetchColumn();
$coord = $db->query("SELECT email FROM users WHERE role='coordinator' AND is_active=1 LIMIT 1")->fetchColumn();

echo "\nOne user cannot reach another user's material\n$line\n";
echo "base:       $base\n";
echo "document A: {$a['doc_id']} ({$a['doc_type']}, {$a['format']}) placement {$a['wf_id']}, {$a['student_email']}\n";
echo "document B: {$b['doc_id']} ({$b['doc_type']}, {$b['format']}) placement {$b['wf_id']}, {$b['student_email']}\n";
echo "outsider:   " . ($outsiderEmail ?: '(none found)') . "\n$line\n";

$jarA = sys_get_temp_dir() . '/t7_a.txt';
$jarO = sys_get_temp_dir() . '/t7_o.txt';
$jarC = sys_get_temp_dir() . '/t7_c.txt';

// -------- 1. Apache serves nothing out of storage/
$fileName = rawurlencode(basename(str_replace('\\', '/', (string)$a['file_path'])));
[$code, $body, $err] = http($base . '/storage/documents/' . $fileName);
if ($err) { echo "curl error: $err\n"; exit(1); }
// A non-200 means the server refused. Apache's own 403 page is HTML, so the
// body is only worth sniffing when the request actually succeeded.
check('NFR-V1', 'The documents folder is not served by the web server.',
    $code !== 200,
    "GET /storage/documents/$fileName\n"
    . 'status ' . $code . ($code === 200
        ? '   returned a document: ' . (looksLikeDocument($body) ? 'YES' : 'no')
        : '   refused by the server'));
        
// -------- 2. no session, no document
[$code, $body] = http($base . '/document.php?id=' . (int)$a['doc_id']);
check('NFR-V1', 'A document cannot be fetched without signing in.',
    !looksLikeDocument($body),
    'GET /document.php?id=' . $a['doc_id'] . " with no session\n"
    . "status $code   returned a document: " . (looksLikeDocument($body) ? 'YES' : 'no'));

// -------- 3. the owner can read it
if (!signIn($base, (string)$a['student_email'], $jarA)) {
    echo "Could not sign in as {$a['student_email']}. Is the password still '" . PW . "'?\n";
    exit(1);
}
[$code, $body] = http($base . '/document.php?id=' . (int)$a['doc_id'], $jarA);
check('NFR-V1', 'The student on the placement can read its document.',
    $code === 200 && looksRight($body, (string)$a['format']),
    "status $code   bytes " . strlen($body) . "   stored format {$a['format']}\n"
    . 'body matches that format: ' . (looksRight($body, (string)$a['format']) ? 'yes' : 'NO'));

// -------- 4. not somebody else's
[$code, $body] = http($base . '/document.php?id=' . (int)$b['doc_id'], $jarA);
check('NFR-V1', "A student cannot read another student's document.",
    $code === 403 && !looksLikeDocument($body),
    'as ' . $a['student_email'] . ' requesting document ' . $b['doc_id'] . "\n"
    . "status $code (expected 403)   returned a document: " . (looksLikeDocument($body) ? 'YES' : 'no'));

// -------- 5. nor an unrelated poster
if ($outsiderEmail && signIn($base, (string)$outsiderEmail, $jarO)) {
    [$code, $body] = http($base . '/document.php?id=' . (int)$a['doc_id'], $jarO);
    check('NFR-V2', 'A poster cannot read a placement they neither host nor supervise.',
        $code === 403 && !looksLikeDocument($body),
        "as $outsiderEmail requesting document {$a['doc_id']}\n"
        . "status $code (expected 403)   returned a document: " . (looksLikeDocument($body) ? 'YES' : 'no'));
} else {
    echo "NFR-V2    SKIP   No unrelated poster account available.\n";
}

// -------- 6. the coordinator may
$coordOk = $coord && signIn($base, (string)$coord, $jarC);
if ($coordOk) {
    [$code, $body] = http($base . '/document.php?id=' . (int)$a['doc_id'], $jarC);
    check('NFR-V1', 'The coordinator can read any placement document.',
        $code === 200 && looksRight($body, (string)$a['format']),
        "as $coord   status $code   body matches stored format: "
        . (looksRight($body, (string)$a['format']) ? 'yes' : 'NO'));
}

// -------- 7. no acting on a foreign placement
$st = $db->prepare("SELECT current_state FROM workflow_states WHERE id = ?");
$st->execute([(int)$b['wf_id']]);
$stateBefore = (string)$st->fetchColumn();
http($base . '/student/my-placement.php', $jarA, [
    'workflow_id' => (int)$b['wf_id'], 'transition' => 'begin_documentation', 'signature' => '',
]);
$st->execute([(int)$b['wf_id']]);
$stateAfter = (string)$st->fetchColumn();
check('NFR-V1', "A student cannot act on another student's placement.",
    $stateAfter === $stateBefore,
    'posted begin_documentation for placement ' . $b['wf_id'] . ' as ' . $a['student_email'] . "\n"
    . "state before: $stateBefore   after: $stateAfter");

// -------- 8. a payload comes back inert
// admin/offer-reviews.php echoes its search term back into the input. That is
// the page in this system that genuinely reflects user text, so it is the one
// worth probing. internships.php has no search parameter at all.
if ($coordOk) {
    $payload = '<script>alert(1)</script>';
    [$code, $body] = http($base . '/admin/offer-reviews.php?q=' . urlencode($payload), $jarC);
    $raw     = str_contains($body, $payload);
    $escaped = str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;');
    check('NFR-S3', 'A script submitted by a user comes back inert.',
        !$raw,
        "GET /admin/offer-reviews.php?q=<script>alert(1)</script>   status $code\n"
        . 'executable <script> in the response: ' . ($raw ? 'YES' : 'no') . "\n"
        . 'the same text present but neutralised: ' . ($escaped ? 'yes' : 'no, not reflected at all'));
}

foreach ([$jarA, $jarO, $jarC] as $j) @unlink($j);
echo "$line\n";
printf("checks passed: %d   failed: %d\n\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);