<?php
/**
 * FormReceiver — webhook endpoint for Google Forms submissions (report §8.5.6).
 *
 * Google Forms + an Apps Script trigger POST here on every submission. This
 * endpoint turns an external submission into an internal lifecycle transition
 * in four steps:
 *
 *   1. Authenticate — the POST must carry the shared secret (NFR-S4).
 *   2. Correlate    — the opaque token identifies the placement.
 *   3. Route        — the current state decides which transition the form fires.
 *   4. Fire         — the lifecycle engine runs the transition and its actions.
 *
 * Accepts either a JSON body or form-encoded fields, so it works both from
 * Apps Script (JSON) and from the local "simulate submission" control.
 *
 * Responds with JSON and an appropriate HTTP status.
 */

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/webhook_config.php';
require __DIR__ . '/includes/assessment_render.php';
require __DIR__ . '/includes/LifecycleStateMachine.php';

header('Content-Type: application/json');

/**
 * Append one line to storage/webhook.log, then answer.
 *
 * Without this, a submission that never arrives and one that arrives and is
 * rejected look exactly the same from the portal: nothing happens. The log is
 * the difference between "Google never called" and "Google called and the
 * secret was wrong", which are opposite problems with opposite fixes.
 *
 * It is also the honest answer to "prove this is really wired up".
 */
function respond(int $code, array $body): void
{
    $dir = __DIR__ . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);

    @file_put_contents(
        $dir . '/webhook.log',
        sprintf(
            "[%s] %d %s token=%s kind=%s via=%s%s\n",
            date('Y-m-d H:i:s'),
            $code,
            empty($body['ok']) ? 'REJECTED' : 'accepted',
            substr((string)($GLOBALS['token'] ?? ''), 0, 12) ?: '-',
            (string)($GLOBALS['formKind'] ?? '-'),
            $_SERVER['REMOTE_ADDR'] ?? '-',
            isset($body['error']) ? ' — ' . $body['error']
                : (isset($body['note']) ? ' — ' . $body['note'] : '')
        ),
        FILE_APPEND | LOCK_EX
    );

    http_response_code($code);
    echo json_encode($body);
    exit;
}

// ---- Parse input (JSON body or form-encoded) -------------------------------
$raw = file_get_contents('php://input');
$data = [];
if ($raw !== '' && ($json = json_decode($raw, true)) !== null) {
    $data = $json;
} else {
    $data = $_POST;
}

$secret  = $data['secret']  ?? ($_GET['secret']  ?? '');
$token   = $data['token']   ?? ($_GET['token']   ?? '');
$formKind = $data['kind']   ?? ($_GET['kind']    ?? '');
$submittedBy = $data['submitted_by'] ?? null;
$payload = isset($data['answers']) ? json_encode($data['answers']) : null;

// ---- STEP 1: Authenticate --------------------------------------------------
if (!hash_equals(WEBHOOK_SECRET, (string)$secret)) {
    respond(401, ['ok' => false, 'error' => 'Invalid or missing secret.']);
}

// ---- STEP 2: Correlate -----------------------------------------------------
// Two kinds arrive by form, and they are the two that come from outside the
// university: the evaluation written by whoever supervised the student at the
// host, and the academic tutor's assessment.
//
// The student's own final report is not here. It is a document they write, so
// they upload it as a PDF from their placement page — a different door into
// the same three-way join.
$validKinds = ['company_evaluation', 'professor_assessment'];
if (!in_array($formKind, $validKinds, true)) {
    respond(400, ['ok' => false, 'error' => "Unknown form kind: $formKind"]);
}
if ($token === '') {
    respond(400, ['ok' => false, 'error' => 'Missing correlation token.']);
}

$engine = new LifecycleStateMachine($db);
$wf = $engine->loadByToken($token);
if (!$wf) {
    respond(404, ['ok' => false, 'error' => 'No placement matches that token.']);
}

// ---- Normalise the answers before they are stored --------------------------
// A Google Form sends a scale answer worded as it appears on screen ("4 —
// Excellent") and a choice as its visible label; this project's own form
// sends the bare code. Both mean the same thing, so both are reduced to the
// same shape here, at the one door every submission comes through. Otherwise
// the stored record would remember which front end happened to be in use.
//
// Nothing is rejected for being incomplete. Google enforces its own required
// fields, and a half-filled assessment that actually arrived is worth more
// than a 400 the respondent will never see. Unknown keys are dropped; the
// two underscore-prefixed notes about when and how it arrived are kept.
if ($payload !== null && ($form = assessmentForm($formKind))) {
    $incoming  = json_decode($payload, true) ?: [];
    $collected = assessmentCollect($form, $incoming);
    $clean     = $collected['answers'];

    foreach (['_date', '_via'] as $meta) {
        if (isset($incoming[$meta])) $clean[$meta] = $incoming[$meta];
    }
    $clean += ['_date' => date('Y-m-d'), '_via' => 'unknown'];

    if ($collected['missing']) {
        $clean['_incomplete'] = implode(',', $collected['missing']);
    }
    $payload = json_encode($clean);

    if (($submittedBy === null || trim((string)$submittedBy) === '')
        && !empty($clean['respondent'])) {
        $submittedBy = $clean['respondent'];
    }
}

// ---- STEP 3 + 4: Route and fire (handled inside the engine) ---------------
$result = $engine->handleSubmission($wf, $formKind, $submittedBy, $payload);

respond(200, array_merge(['ok' => true], $result));
