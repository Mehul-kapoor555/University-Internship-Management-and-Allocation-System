<?php
/**
 * tests/t3_diagnose.php — answers two questions the first two runs raised.
 * Read-only.  Run: C:\xampp\php\php.exe tests\t3_diagnose.php
 */
require __DIR__ . '/../includes/db.php';
$line = str_repeat('-', 78);
$q = function (string $sql) use ($db) { return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); };
$show = function (string $title, array $rows) use ($line) {
    echo "\n$title\n$line\n";
    if (!$rows) { echo "  (no rows)\n"; return; }
    echo '  ' . implode(' | ', array_keys($rows[0])) . "\n";
    foreach ($rows as $r) echo '  ' . implode(' | ', array_map(fn($v) => (string)$v, $r)) . "\n";
};

$show('Cycles', $q("
    SELECT id, name, current_state, current_round, is_active, documentation_open
    FROM academic_cycles ORDER BY id"));

$show('Rounds, with what each produced', $q("
    SELECT r.id AS round_id, r.cycle_id, r.status, r.blocking_pairs,
           COUNT(a.id) AS allocations,
           SUM(a.decision = 'accepted') AS accepted
    FROM matching_rounds r
    LEFT JOIN allocations a ON a.round_id = r.id
    GROUP BY r.id, r.cycle_id, r.status, r.blocking_pairs
    ORDER BY r.id"));

$show('Capacity against accepted allocations, PER CYCLE', $q("
    SELECT r.cycle_id, o.id AS offer_id, o.capacity,
           COUNT(a.id) AS accepted_in_cycle,
           CASE WHEN COUNT(a.id) > o.capacity THEN 'OVER' ELSE 'ok' END AS verdict
    FROM internship_offers o
    JOIN allocations a ON a.offer_id = o.id AND a.decision = 'accepted'
    JOIN matching_rounds r ON r.id = a.round_id
    GROUP BY r.cycle_id, o.id, o.capacity
    HAVING COUNT(a.id) > o.capacity
    ORDER BY r.cycle_id, o.id"));

$show('Did the unstable round reach students? Its cycle history', $q("
    SELECT t.id, t.cycle_id, t.from_state, t.to_state, t.transition_key,
           t.round_number, t.guard_result, t.transitioned_at
    FROM cycle_state_transitions t
    WHERE t.cycle_id = (SELECT cycle_id FROM matching_rounds WHERE id = 5)
    ORDER BY t.id"));

$show('Mail log by status and month', $q("
    SELECT status, DATE_FORMAT(created_at,'%Y-%m') AS month, COUNT(*) AS n,
           SUM(provider_message IS NOT NULL) AS with_provider_reply,
           SUM(delivered_to IS NOT NULL) AS with_delivered_to
    FROM sent_emails GROUP BY status, month ORDER BY month, status"));

echo "\n$line\nIs a mail key configured? ";
require __DIR__ . '/../includes/mail_config.php';
echo (defined('BREVO_API_KEY') && BREVO_API_KEY !== '' ? "yes\n" : "no, it is blank\n");
echo "Redirect address: " . (defined('MAIL_REDIRECT_TO') ? MAIL_REDIRECT_TO : '(undefined)') . "\n\n";