<?php
/**
 * Removes the orphaned rounds left by the performance test.
 *
 * t5_performance.php --full calls the matching engine directly, ten times.
 * admin/cycle-control.php clears the previous round before re-running, but
 * calling the engine straight from a script skips that, so every run added a
 * round and the old ones stayed. A round nobody verified or published is still
 * 'running', which is what identifies them. ON DELETE CASCADE takes their
 * allocations and traces with them.
 *
 * db.php already loads functions.php, which is where recomputeOfferFilled lives.
 */
require __DIR__ . '/../includes/db.php';

$cycleId = (int)($argv[1] ?? 10);

$n = $db->prepare("SELECT COUNT(*) FROM matching_rounds WHERE cycle_id = ? AND status = 'running'");
$n->execute([$cycleId]);
$count = (int)$n->fetchColumn();

$del = $db->prepare("DELETE FROM matching_rounds WHERE cycle_id = ? AND status = 'running'");
$del->execute([$cycleId]);

recomputeOfferFilled($db, $cycleId);

echo "Removed $count unverified rounds from cycle $cycleId and recounted the seats.\n";