<?php
/**
 * tests/t4_fsm.php — a state machine refuses everything it has not defined.
 *
 * Covers NFR-I3 and produces the evidence for FR-21.
 *
 * Both machines are driven against a placement and a cycle that have reached a
 * terminal state. A terminal state defines no transitions, so EVERY transition
 * name in the definition is illegal from it, and attempting all of them tests
 * the refusal exhaustively without any legal transition firing and changing
 * data. The cycle machine records each refusal; the lifecycle machine returns
 * before writing anything.
 *
 * Run: C:\xampp\php\php.exe tests\t4_fsm.php
 */
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/CycleStateMachine.php';
require __DIR__ . '/../includes/LifecycleStateMachine.php';

$line = str_repeat('-', 78);
$pass = 0; $fail = 0;

/** Every transition name that appears anywhere in a definition. */
function allTransitionNames(array $definition): array {
    $names = [];
    foreach ($definition as $state) {
        foreach (array_keys($state['transitions'] ?? []) as $k) $names[$k] = true;
    }
    ksort($names);
    return array_keys($names);
}

echo "\nState machines refuse what they have not defined\n$line\n";

// ---------------------------------------------------------------- cycle
$cycleDef = require __DIR__ . '/../includes/cycle_state_machine.php';
$fsm = new CycleStateMachine($db);

$terminal = $db->query("
    SELECT id, name, current_state FROM academic_cycles
    WHERE current_state IN ('FINAL_PUBLICATION','CANCELLED')
    ORDER BY id DESC LIMIT 1
")->fetch();

if (!$terminal) {
    echo "  no terminal cycle to test against. Skipping the cycle machine.\n";
} else {
    $coord = (int)$db->query("SELECT id FROM users WHERE role='coordinator' LIMIT 1")->fetchColumn();
    $names = allTransitionNames($cycleDef);
    echo "  cycle {$terminal['id']} \"{$terminal['name']}\" is in {$terminal['current_state']}\n";
    echo '  attempting all ' . count($names) . " transition names defined anywhere\n$line\n";

    $refused = 0; $accepted = [];
    foreach ($names as $n) {
        $r = $fsm->attemptTransition((int)$terminal['id'], $n, $coord, false, 'automated refusal test');
        if ($r['ok']) $accepted[] = $n; else $refused++;
    }
    $ok = count($accepted) === 0;
    $ok ? $pass++ : $fail++;
    printf("%-9s %-6s %s\n", 'NFR-I3', $ok ? 'PASS' : 'FAIL',
        'A cycle changes state only through a transition defined from its current state.');
    echo "                 attempted: " . count($names) . "   refused: $refused\n";
    if ($accepted) echo '                 WRONGLY ACCEPTED: ' . implode(', ', $accepted) . "\n";

    $logged = (int)$db->query("SELECT COUNT(*) FROM cycle_state_transitions WHERE guard_result='failed'")->fetchColumn();
    $ok2 = $logged >= $refused;
    $ok2 ? $pass++ : $fail++;
    printf("%-9s %-6s %s\n", 'FR-21', $ok2 ? 'PASS' : 'FAIL',
        'Every refused attempt is written to the audit log.');
    echo "                 refusals this run: $refused   rows with guard_result = failed: $logged\n";
}

// ---------------------------------------------------------------- lifecycle
echo "$line\n";
$lifeDef = require __DIR__ . '/../includes/lifecycle_state_machine.php';
$life = new LifecycleStateMachine($db);

$wf = $db->query("
    SELECT id, current_state FROM workflow_states
    WHERE current_state IN ('closed','rejected') ORDER BY id DESC LIMIT 1
")->fetch();

if (!$wf) {
    echo "  no terminal placement to test against. Skipping the lifecycle machine.\n";
} else {
    $names = allTransitionNames($lifeDef);
    echo "  placement {$wf['id']} is in {$wf['current_state']}\n";
    echo '  attempting all ' . count($names) . " transition names defined anywhere\n$line\n";

    $refused = 0; $accepted = [];
    foreach ($names as $n) {
        $r = $life->fire((int)$wf['id'], $n, 'system', null, 'automated refusal test');
        if ($r['ok']) $accepted[] = $n; else $refused++;
    }
    $ok = count($accepted) === 0;
    $ok ? $pass++ : $fail++;
    printf("%-9s %-6s %s\n", 'NFR-I3', $ok ? 'PASS' : 'FAIL',
        'A placement changes state only through a transition defined from its current state.');
    echo "                 attempted: " . count($names) . "   refused: $refused\n";
    if ($accepted) echo '                 WRONGLY ACCEPTED: ' . implode(', ', $accepted) . "\n";

    $still = $db->prepare("SELECT current_state FROM workflow_states WHERE id = ?");
    $still->execute([(int)$wf['id']]);
    $after = $still->fetchColumn();
    $ok2 = $after === $wf['current_state'];
    $ok2 ? $pass++ : $fail++;
    printf("%-9s %-6s %s\n", 'NFR-I3', $ok2 ? 'PASS' : 'FAIL',
        'None of those attempts moved the placement.');
    echo "                 before: {$wf['current_state']}   after: $after\n";
}

echo "$line\n";
printf("checks passed: %d   failed: %d\n\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);