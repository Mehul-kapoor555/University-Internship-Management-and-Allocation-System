<?php
require_once __DIR__ . '/mail_config.php';

/**
 * Mailer — integration adapter around Brevo's transactional email API.
 *
 * The rest of the system never talks to Brevo directly; it calls
 * Mailer::send() with plain arguments and the adapter handles delivery.
 *
 * Two things happen on the way out:
 *
 *   1. REDIRECT. The accounts here carry placeholder addresses on domains
 *      that do not exist, so every message is delivered to MAIL_REDIRECT_TO
 *      instead, with the intended recipient named in the subject line and in
 *      a banner at the top of the body. Who the message was *for* is never
 *      lost — only the envelope changes.
 *
 *   2. RECORD. One row per message in sent_emails, holding both the intended
 *      recipient and the address it was actually delivered to, so the Email
 *      log tells the truth about both.
 *
 * Delivery outcome is stored as 'sent' or 'failed'. ('demo' survives in the
 * status column for rows written before demo mode was removed.)
 */
class Mailer
{
    /**
     * Send (or, in demo mode, record) one email.
     *
     * @return array{ok:bool,status:string,message:?string,email_id:?int}
     */
    public static function send(
        PDO $db,
        string $toEmail,
        ?string $toName,
        string $subject,
        string $htmlBody,
        ?string $category = null,
        ?int $relatedUserId = null
    ): array {

        // --- No key, no send -------------------------------------------------
        if (BREVO_API_KEY === '') {
            $id = self::record($db, $toEmail, $toName, $subject, $htmlBody,
                               $category, $relatedUserId, 'failed',
                               'No Brevo API key configured in includes/mail_config.php.',
                               null, null);
            return ['ok' => false, 'status' => 'failed',
                    'message' => 'No Brevo API key configured.', 'email_id' => $id];
        }

        // --- Redirect ---------------------------------------------------------
        // The message keeps its intended recipient everywhere it is recorded
        // or displayed. Only the address handed to Brevo changes, and the
        // reader is told so in the first thing they see.
        $deliverTo = $toEmail;
        $outSubject = $subject;
        $outBody    = $htmlBody;

        if (MAIL_REDIRECT_TO !== '' && strcasecmp(MAIL_REDIRECT_TO, $toEmail) !== 0) {
            $deliverTo  = MAIL_REDIRECT_TO;
            $outSubject = '[→ ' . $toEmail . '] ' . $subject;
            $outBody    = self::redirectBanner($toEmail, $toName) . $htmlBody;
        }

        $payload = json_encode([
            'sender' => ['name' => MAIL_FROM_NAME, 'email' => MAIL_FROM_EMAIL],
            'to'     => [['email' => $deliverTo, 'name' => $toName ?: $toEmail]],
            'subject'     => $outSubject,
            'htmlContent' => $outBody,
        ]);

        [$httpCode, $respBody, $curlError] = self::httpPost(BREVO_ENDPOINT, $payload);

        if ($curlError) {
            $id = self::record($db, $toEmail, $toName, $subject, $htmlBody,
                               $category, $relatedUserId, 'failed',
                               'cURL error: ' . $curlError, null, $deliverTo);
            return ['ok' => false, 'status' => 'failed',
                    'message' => $curlError, 'email_id' => $id];
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            $decoded = json_decode($respBody, true);
            $msgId = $decoded['messageId'] ?? ('HTTP ' . $httpCode);
            $id = self::record($db, $toEmail, $toName, $subject, $htmlBody,
                               $category, $relatedUserId, 'sent',
                               (string)$msgId, date('Y-m-d H:i:s'), $deliverTo);
            return ['ok' => true, 'status' => 'sent',
                    'message' => (string)$msgId, 'email_id' => $id];
        }

        // Non-2xx response.
        $id = self::record($db, $toEmail, $toName, $subject, $htmlBody,
                           $category, $relatedUserId, 'failed',
                           'HTTP ' . $httpCode . ': ' . substr($respBody, 0, 300), null, $deliverTo);
        return ['ok' => false, 'status' => 'failed',
                'message' => 'HTTP ' . $httpCode, 'email_id' => $id];
    }

    /**
     * Convenience: look up a user's email by id and send to them.
     * Silently no-ops if the user has no email row.
     */
    public static function sendToUser(
        PDO $db, int $userId, string $subject, string $htmlBody,
        ?string $category = null
    ): array {
        $stmt = $db->prepare(
            "SELECT email, CONCAT(first_name,' ',last_name) AS name FROM users WHERE id = ?"
        );
        $stmt->execute([$userId]);
        $u = $stmt->fetch();
        if (!$u) {
            return ['ok' => false, 'status' => 'failed',
                    'message' => 'User not found', 'email_id' => null];
        }
        return self::send($db, $u['email'], $u['name'], $subject, $htmlBody,
                          $category, $userId);
    }

    /**
     * Minimal, safe HTML wrapper so messages look like real emails without a
     * template engine. Body text is passed through as trusted HTML by callers.
     */
    /**
     * The notice that opens a redirected message.
     *
     * Without it, one mailbox holding forty messages proves nothing: they all
     * look the same and none of them says who it was for. With it, the
     * routing decision is the first thing the reader sees, which makes the
     * mailbox itself the evidence that addressing works.
     */
    private static function redirectBanner(string $intendedEmail, ?string $intendedName): string
    {
        $who = $intendedName
            ? htmlspecialchars($intendedName, ENT_QUOTES) . ' (' . htmlspecialchars($intendedEmail, ENT_QUOTES) . ')'
            : htmlspecialchars($intendedEmail, ENT_QUOTES);

        return '<div style="font-family:Arial,Helvetica,sans-serif;background:#fff8e1;'
             . 'border:1px solid #f0d58c;border-radius:6px;padding:10px 14px;margin:0 0 16px;'
             . 'font-size:12px;color:#6b5400;line-height:1.5;">'
             . '<strong>Redirected message.</strong> This was addressed to <strong>' . $who . '</strong>'
             . ' and delivered here because the system is running with demonstration accounts,'
             . ' whose addresses are not real. Clearing MAIL_REDIRECT_TO sends it to the'
             . ' intended recipient instead, with no other change.'
             . '</div>';
    }

    public static function wrap(string $heading, string $bodyHtml): string
    {
        $safeHeading = htmlspecialchars($heading, ENT_QUOTES);
        return
            '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:auto;'
          . 'border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;">'
          . '<div style="background:#1e3a5f;color:#fff;padding:16px 20px;font-size:18px;">'
          . $safeHeading . '</div>'
          . '<div style="padding:20px;color:#111827;font-size:14px;line-height:1.6;">'
          . $bodyHtml
          . '<hr style="border:none;border-top:1px solid #e5e7eb;margin:20px 0;">'
          . '<div style="color:#6b7280;font-size:12px;">'
          . 'This is an automated message from the University Internship Management System.'
          . '</div></div></div>';
    }

    // ---- internals ----------------------------------------------------------

    private static function record(
        PDO $db, string $toEmail, ?string $toName, string $subject, string $body,
        ?string $category, ?int $relatedUserId, string $status,
        ?string $providerMessage, ?string $sentAt, ?string $deliveredTo = null
    ): ?int {
        try {
            // to_email is who the message was for; delivered_to is where it
            // actually went. Keeping both is what lets the Email log stay
            // honest while every message lands in one mailbox.
            $stmt = $db->prepare("
                INSERT INTO sent_emails
                  (to_email, to_name, subject, body_html, category, status,
                   provider_message, related_user_id, sent_at, delivered_to)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$toEmail, $toName, $subject, $body, $category, $status,
                            $providerMessage, $relatedUserId, $sentAt, $deliveredTo]);
            return (int)$db->lastInsertId();
        } catch (Throwable $e) {
            // Never let mail logging break the caller's transaction path.
            return null;
        }
    }

    private static function httpPost(string $url, string $jsonPayload): array
    {
        if (!function_exists('curl_init')) {
            return [0, '', 'PHP cURL extension is not enabled.'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $jsonPayload,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'accept: application/json',
                'content-type: application/json',
                'api-key: ' . BREVO_API_KEY,
            ],
        ]);
        $body = curl_exec($ch);
        $err  = curl_errno($ch) ? curl_error($ch) : null;
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, $body === false ? '' : $body, $err];
    }
}
