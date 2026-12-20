<?php
/**
 * forgot-password.php — ask for a reset link.
 *
 * The one thing internal messaging cannot do. A person who cannot sign in
 * cannot read an inbox inside the application, so this message has to leave
 * the building — which is the real justification for the Brevo integration.
 *
 * Two rules worth knowing about:
 *
 *   The page gives the same answer whether or not the address exists. An
 *   honest "no such account" turns this form into a way to discover who is
 *   registered, which is worth more to an attacker than it is to a user who
 *   mistyped their own address.
 *
 *   The token is stored hashed. What goes in the email is the only copy of
 *   the plain token in existence, so a leaked database yields no usable
 *   links.
 */
require 'includes/db.php';
require 'includes/auth.php';
require_once 'includes/Mailer.php';

$sent  = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter the email address you registered with.';
    } else {
        $stmt = $db->prepare("SELECT id, first_name, last_name, is_active FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Only active accounts. A pending registration has its own email
        // telling it to wait, and letting someone reset the password on an
        // account that cannot sign in only produces a second dead end.
        if ($user && (int)$user['is_active'] === 1) {
            // One live link at a time: requesting a new one retires the old.
            $db->prepare("UPDATE password_resets SET used_at = NOW()
                          WHERE user_id = ? AND used_at IS NULL")
               ->execute([$user['id']]);

            $token   = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + PASSWORD_RESET_TTL_MINUTES * 60);

            $db->prepare("INSERT INTO password_resets
                            (user_id, token_hash, expires_at, created_ip)
                          VALUES (?, ?, ?, ?)")
               ->execute([
                   $user['id'],
                   hash('sha256', $token),
                   $expires,
                   $_SERVER['REMOTE_ADDR'] ?? null,
               ]);

            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $link   = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
                    . BASE_URL . '/reset-password.php?token=' . urlencode($token);

            Mailer::send(
                $db, $email, trim($user['first_name'] . ' ' . $user['last_name']),
                'Reset your password — UniME Internship System',
                Mailer::wrap('Reset your password',
                    '<p>Hello ' . htmlspecialchars($user['first_name'], ENT_QUOTES) . ',</p>'
                  . '<p>Someone asked to reset the password for this account. If that was you, '
                  . 'use the link below. It is valid for '
                  . PASSWORD_RESET_TTL_MINUTES . ' minutes and can be used once.</p>'
                  . '<p><a href="' . htmlspecialchars($link, ENT_QUOTES) . '" '
                  . 'style="display:inline-block;background:#1e3a5f;color:#fff;text-decoration:none;'
                  . 'padding:10px 18px;border-radius:6px;">Choose a new password</a></p>'
                  . '<p style="color:#6b7280;font-size:13px;word-break:break-all;">'
                  . 'If the button does not work, paste this into your browser:<br>'
                  . htmlspecialchars($link, ENT_QUOTES) . '</p>'
                  . '<p style="color:#6b7280;font-size:13px;">If this was not you, ignore this '
                  . 'message. Your password has not changed.</p>'),
                'password_reset', (int)$user['id']
            );
        }

        // Same answer either way.
        $sent = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Forgot password · UNIME Internship System</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">
</head>
<body>
<div class="auth-shell">
    <div class="auth-box">
        <div class="eyebrow">Università di Messina</div>
        <h1>Forgot password</h1>

        <?php if ($sent): ?>
            <div class="alert alert-success">
                If that address belongs to an active account, a reset link is on its way.
                It expires in <?= (int)PASSWORD_RESET_TTL_MINUTES ?> minutes.
            </div>
            <p class="foot-note"><a href="<?= BASE_URL ?>/login.php">Back to sign in</a></p>
        <?php else: ?>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <p style="font-size:13px;color:#6b7280;margin-bottom:14px;">
                Enter the address you registered with and we will email you a link
                to choose a new password.
            </p>

            <form method="POST">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" required autofocus
                       value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                <button type="submit" class="btn btn-primary">Email me a reset link</button>
            </form>
            <p class="foot-note">Remembered it? <a href="<?= BASE_URL ?>/login.php">Sign in</a></p>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
