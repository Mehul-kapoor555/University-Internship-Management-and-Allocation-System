<?php
/**
 * tests/fix_password_hashes.php — give every account its own hash.
 *
 * The seed computed password_hash('123') once and reused the string for every
 * account, so all 51 users share one hash. bcrypt salts per call; reusing the
 * output defeats that, and cracking one account cracks all of them.
 *
 * Only accounts still carrying the duplicated hash are touched, so anybody who
 * has genuinely changed their password keeps it. The password itself does not
 * change, only the hash behind it.
 *
 * Run: C:\xampp\php\php.exe tests\fix_password_hashes.php
 */
require __DIR__ . '/../includes/db.php';

$dup = $db->query("
    SELECT password_hash FROM users
    GROUP BY password_hash HAVING COUNT(*) > 1
    ORDER BY COUNT(*) DESC LIMIT 1
")->fetchColumn();

if (!$dup) { echo "No shared hash found. Nothing to do.\n"; exit(0); }

$ids = $db->prepare("SELECT id FROM users WHERE password_hash = ?");
$ids->execute([$dup]);
$rows = $ids->fetchAll();

$upd = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
foreach ($rows as $r) {
    $upd->execute([password_hash('123', PASSWORD_DEFAULT), (int)$r['id']]);
}
echo 'Re-hashed ' . count($rows) . " accounts. The password is still 123.\n";