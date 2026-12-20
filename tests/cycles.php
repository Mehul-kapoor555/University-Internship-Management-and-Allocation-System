<?php
require __DIR__ . '/../includes/db.php';
foreach ($db->query("SELECT id, name, current_state, current_round, is_active
                     FROM academic_cycles ORDER BY id") as $r) {
    printf("%3d  %-20s %-24s round %d  %s\n",
        $r['id'], $r['name'], $r['current_state'], $r['current_round'],
        $r['is_active'] ? 'ACTIVE' : '');
}
