<?php
/**
 * document.php — the only route to a generated document.
 *
 * storage/ is closed to Apache, so every document is fetched through here and
 * is checked first. Four kinds of person may read a placement's documents, and
 * the list is the same one the lifecycle definition calls visible_to:
 *
 *   the coordinator          — all of them
 *   the student              — their own placement
 *   the offer's poster       — the placement they are hosting
 *   the academic tutor       — the placement they supervise
 *
 * Anybody else gets 403, whether or not they guessed a real document id.
 *
 * Superseded versions are served too, because a withdrawn draft is part of the
 * placement's record and the coordinator's placement file links to it. What
 * decides access is who is asking, not which version it is.
 */

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';

requireLogin();

$docId = (int)($_GET['id'] ?? 0);
if ($docId <= 0) {
    http_response_code(400);
    exit('No document named.');
}

$me   = currentUser();
$uid  = (int)($me['id'] ?? 0);
$role = (string)($me['role'] ?? '');

// One query answers both questions: does the document exist, and is this user
// connected to its placement. Asking them separately would let a 404 and a 403
// be told apart, which is itself a disclosure: it would confirm which document
// ids are real.
$stmt = $db->prepare("
    SELECT g.file_path, g.format, g.doc_type
    FROM generated_documents g
    JOIN workflow_states w   ON w.id = g.workflow_id
    JOIN allocations a       ON a.id = w.allocation_id
    JOIN students s          ON s.id = a.student_id
    JOIN internship_offers o ON o.id = a.offer_id
    LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
    LEFT JOIN professors pr  ON pr.id = sa.professor_id
    WHERE g.id = ?
      AND ( ? = 'coordinator'
         OR s.user_id = ?
         OR o.posted_by_user_id = ?
         OR pr.user_id = ? )
    LIMIT 1
");
$stmt->execute([$docId, $role, $uid, $uid, $uid]);
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(403);
    exit('That document is not available to you.');
}

// The stored path is absolute and was written by this application, but it is
// resolved and checked against the documents folder anyway. A path that does
// not sit inside it is refused rather than streamed, so no stored value can
// ever reach outside the folder it is supposed to describe.
$base = realpath(__DIR__ . '/storage/documents');
$real = realpath((string)$doc['file_path']);

if ($base === false || $real === false || strncmp($real, $base, strlen($base)) !== 0) {
    http_response_code(404);
    exit('That document is no longer on disk.');
}

$mime = ($doc['format'] ?? 'pdf') === 'html' ? 'text/html; charset=utf-8' : 'application/pdf';
$name = $doc['doc_type'] . '.' . (($doc['format'] ?? 'pdf') === 'html' ? 'html' : 'pdf');

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($real));
header('Content-Disposition: inline; filename="' . $name . '"');
// Not a public document. Keep it out of shared caches.
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

readfile($real);