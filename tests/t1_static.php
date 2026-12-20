<?php
/**
 * tests/t1_static.php — static properties of the source.
 *
 * Covers NFR-S2, NFR-A2, NFR-S1 and FR-04. Reads files only; touches no data.
 * Run: C:\xampp\php\php.exe tests\t1_static.php
 */

$root = realpath(__DIR__ . '/..');
$skipDirs = ['lib', 'assets', '.git', 'storage', 'tests', 'engines'];

// Pages correctly reachable without a session.
$publicAllowList = [
    'index.php', 'login.php', 'logout.php', 'register.php',
    'pending-approval.php', 'forgot-password.php', 'reset-password.php',
    'form-receiver.php',
];

$files = [];
$it = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        function ($current) use ($skipDirs) {
            if ($current->isDir()) return !in_array($current->getFilename(), $skipDirs, true);
            return strtolower($current->getExtension()) === 'php';
        }
    )
);
foreach ($it as $f) $files[] = $f->getPathname();
sort($files);
$rel = fn($p) => str_replace([$root . DIRECTORY_SEPARATOR, '\\'], ['', '/'], $p);

// A double-quoted string that BEGINS with a SQL verb. Anchoring on the verb is
// what keeps HTML and CSS blocks out of the results: a stylesheet contains
// quotes and dollars in abundance but never opens with SELECT.
$sqlString = '/"\s*(?:--[^\n]*\n\s*)*(?:SELECT|INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\b[^"]{0,3000}"/is';

$prepared = 0; $queryCalls = 0; $execCalls = 0;
$requestInSql = [];      // the hard failure: request data inside SQL text
$varInSql = [];          // for review: any variable inside SQL text
$auditWrites = []; $unguarded = []; $escapes = 0; $weakHash = []; $pageCount = 0;
$auditTables = ['cycle_state_transitions', 'lifecycle_transitions'];

foreach ($files as $path) {
    $src = file_get_contents($path);
    $r = $rel($path);
    $isInclude = str_starts_with($r, 'includes/');

    $prepared   += preg_match_all('/->prepare\s*\(/', $src);
    $queryCalls += preg_match_all('/->query\s*\(/', $src);
    $execCalls  += preg_match_all('/->exec\s*\(/', $src);

    if (preg_match_all($sqlString, $src, $m)) {
        foreach ($m[0] as $stmtText) {
            if (preg_match('/\$_(GET|POST|REQUEST|COOKIE)\b/', $stmtText, $bad)) {
                $requestInSql[] = $r . ' : $_' . $bad[1] . ' inside SQL text';
            }
            if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)/', $stmtText, $vars)) {
                foreach (array_unique($vars[1]) as $v) {
                    if (in_array($v, ['this', 'stmt', 'db'], true)) continue;
                    $varInSql[] = $r . ' : $' . $v;
                }
            }
        }
    }

    foreach ($auditTables as $t) {
        if (preg_match('/\b(UPDATE|DELETE)\b[^;]{0,120}\b' . $t . '\b/i', $src)) {
            $auditWrites[] = $r . ' -> ' . $t;
        }
    }

    $escapes += preg_match_all('/htmlspecialchars\s*\(/', $src);
    if (preg_match('/\b(md5|sha1)\s*\([^)]*pass/i', $src)) $weakHash[] = $r;

    if (!$isInclude && !str_starts_with($r, 'scripts/')) {
        $pageCount++;
        $hasGuard = (bool)preg_match('/require(Role|Login)\s*\(/', $src);
        $isRedirectStub = (bool)preg_match('/header\s*\(\s*[\'"]Location/', $src) && strlen($src) < 1200;
        if (!$hasGuard && !in_array(basename($r), $publicAllowList, true) && !$isRedirectStub) {
            $unguarded[] = $r;
        }
    }
}
$varInSql = array_values(array_unique($varInSql));

$pass = 0; $fail = 0; $info = 0;
$line = str_repeat('-', 78);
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

echo "\nStatic properties of the source\n$line\n";
echo 'PHP files scanned: ' . count($files) . "   (page layer: $pageCount)\n$line\n";

result('NFR-S2', 'No request data reaches the text of a query.',
    count($requestInSql) === 0,
    "prepared statements: $prepared\n"
    . 'query() and exec() calls: ' . ($queryCalls + $execCalls) . "\n"
    . (count($requestInSql) ? "findings:\n  " . implode("\n  ", $requestInSql)
                            : 'occurrences of $_GET, $_POST, $_REQUEST or $_COOKIE in SQL text: 0'));

note('NFR-S2', 'Variables appearing inside SQL text, for review.',
    count($varInSql)
        ? implode("\n", $varInSql) . "\n"
          . 'Each must be a constant fragment defined in its own file, never user input.'
        : 'none');

result('NFR-A2', 'Audit tables are append only in the application.',
    count($auditWrites) === 0,
    count($auditWrites) ? implode("\n", $auditWrites)
                        : 'no UPDATE or DELETE against either audit table');

result('NFR-S1', 'No reversible or unsalted password transformation.',
    count($weakHash) === 0,
    count($weakHash) ? implode("\n", $weakHash) : 'no md5 or sha1 applied to a password');

result('NFR-S3', 'Output escaping is applied across the page layer.',
    $escapes > 0,
    "htmlspecialchars calls: $escapes\n"
    . 'note: a count is coverage, not proof. The submitted payload test completes this.');

result('FR-04', 'Every page carries a role guard unless it is public by design.',
    count($unguarded) === 0,
    count($unguarded) ? "pages with no guard and not on the public list:\n  " . implode("\n  ", $unguarded)
                      : 'all guarded, or on the public list');

echo "$line\n";
printf("checks passed: %d   failed: %d   informational: %d\n\n", $pass, $fail, $info);
exit($fail === 0 ? 0 : 1);