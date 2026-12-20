<?php
/**
 * Webhook configuration for the assessment forms.
 *
 * WEBHOOK_SECRET is the shared secret that must match on both sides: here, and
 * in the Apps Script attached to each Google Form. Without it anyone who found
 * the receiver's address could drive the lifecycle. Change it to a long random
 * string before connecting a real form.
 *
 * ---------------------------------------------------------------------------
 * WHERE THE FORMS LIVE
 * ---------------------------------------------------------------------------
 * The system does not care whether a form is Google's or its own. Both send
 * the same JSON to form-receiver.php — token, secret, kind, answers — so they
 * are two clients of one contract, and the receiver cannot tell them apart.
 *
 * Leave FORM_URLS empty and every form link points at simulate-form.php, the
 * assessment form this project serves itself. It needs no internet, no tunnel
 * and no account, and it already knows the placement from the token.
 *
 * To use a real Google Form instead, fill in the entry below for that kind:
 *
 *   1. Build the form from includes/assessment_forms.php, question by
 *      question, and add one short-answer question called "Reference code".
 *   2. Form menu (⋮) -> Get pre-filled link. Put PLACEHOLDER in the reference
 *      code field, Get link, copy it.
 *   3. Paste it below, cutting everything after the final "=" of the
 *      entry.NNNNNNN parameter. The token is appended there.
 *   4. Extensions -> Apps Script, add an on-form-submit trigger that POSTs
 *      secret, token, kind and answers to:
 *          https://<your public address>/Internship/form-receiver.php
 *
 * Google's servers cannot reach localhost, so step 4 needs a public address.
 * A tunnel such as ngrok provides one without deploying anything: the form is
 * already public on Google's side, and only the reply coming back has to find
 * this machine.
 * ---------------------------------------------------------------------------
 */
define('WEBHOOK_SECRET', 'unime-internship-E2G2iG0O56N1YT4r0X8x8Tk9');

/**
 * Per-kind Google Form prefill URLs, each ending at the "=" of its entry
 * parameter. An empty string means "use this project's own form".
 *
 * They differ per form because the entry ID is unique to each one.
 */
define('FORM_URLS', [
    'company_evaluation'   => 'https://docs.google.com/forms/d/e/1FAIpQLSd3fe16jn-Ca_vaY3Z97VxbiORmt8V3uc1cgCjSi7GdAJtVsw/viewform?usp=pp_url&entry.843360050=',
    'professor_assessment' => 'https://docs.google.com/forms/d/e/1FAIpQLSfCyS4nXlVTOQp8CLKI4UElDyLIHdjoFC5Ekbk-rh3kDURxXQ/viewform?usp=pp_url&entry.1175027782=',
]);

// The project's own assessment form, used whenever FORM_URLS has no entry.
if (!defined('FORM_BASE_URL')) {
    define('FORM_BASE_URL', BASE_URL . '/simulate-form.php');
}

/**
 * The link for one placement and one form kind.
 *
 * A Google Form URL is a template with a placeholder per automatic field;
 * this project's own form carries the token as a query string. Callers do not
 * need to know which, which is what makes swapping one for the other a change
 * to this file alone.
 *
 * $fields supplies the details shown back to the respondent so they can see
 * which placement they are assessing: 'student' and 'placement'. They are
 * prefilled rather than locked, because Google Forms has no read-only
 * question — the reference code is what actually routes the answers, and the
 * portal rejects one that does not match a placement.
 *
 * A URL in the older style, ending at the "=" of a single entry parameter, is
 * still honoured: the token is appended as before. That keeps a half-finished
 * upgrade working instead of silently producing dead links.
 */
function assessmentFormLink(string $kind, string $token, array $fields = []): string
{
    $urls = FORM_URLS;
    $template = $urls[$kind] ?? '';

    if ($template === '') {
        return FORM_BASE_URL . '?token=' . urlencode($token) . '&kind=' . urlencode($kind);
    }

    if (strpos($template, '__TOKEN__') === false) {
        return $template . rawurlencode($token);          // older single-field style
    }

    return str_replace(
        ['__TOKEN__', '__STUDENT__', '__PLACEMENT__'],
        [
            rawurlencode($token),
            rawurlencode(trim((string)($fields['student']   ?? 'Not specified'))),
            rawurlencode(trim((string)($fields['placement'] ?? 'Not specified'))),
        ],
        $template
    );
}

/**
 * An absolute link, for sending to somebody outside the university.
 *
 * BASE_URL is a path, not a URL, so a link built from it alone has no host and
 * is useless the moment it leaves the page it was rendered on. Anything a host
 * is invited to forward must carry the scheme and host too.
 */
function assessmentFormLinkAbsolute(string $kind, string $token, array $fields = []): string
{
    $link = assessmentFormLink($kind, $token, $fields);
    if (preg_match('#^https?://#i', $link)) {
        return $link;                      // a Google Form is already absolute
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . $link;
}
