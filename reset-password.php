<?php
/**
 * reset-password.php — set a new password from an emailed link.
 *
 * The token arrives in the URL and is checked against its stored hash. It is
 * valid once: the row is marked used in the same transaction that changes the
 * password, so a link that is clicked twice, or shared, cannot be replayed.
 *
 * An expired or already-used token is refused with the same wording as a
 * forged one. Telling the difference would confirm that a token had existed,
 * which is information worth nothing to the owner and something to everyone
 * else.
 */
require 'includes/db.php';
require 'includes/auth.php';
require_once 'includes/mail_config.php';

$token = $_POST['token'] ?? ($_GET['token'] ?? '');
$error = '';
$done  = false;

/** The live, unexpired, unused reset row for this token, or null. */
function resetRowFor(PDO $db, string $token): ?array
{
    if ($token === '' || !preg_match('/^[0-9a-f]{64}$/', $token)) {
        return null;
    }
    $stmt = $db->prepare("
        SELECT r.id, r.user_id, u.email, u.first_name
        FROM password_resets r
        JOIN users u ON u.id = r.user_id
        WHERE r.token_hash = ?
          AND r.used_at IS NULL
          AND r.expires_at > NOW()
          AND u.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([hash('sha256', $token)]);
    return $stmt->fetch() ?: null;
}

$row = resetRowFor($db, $token);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pw1 = $_POST['password'] ?? '';
    $pw2 = $_POST['password_confirm'] ?? '';

    if (!$row) {
        $error = 'That link is no longer valid. Request a new one.';
    } elseif (strlen($pw1) < 8) {
        $error = 'Choose a password of at least 8 characters.';
    } elseif ($pw1 !== $pw2) {
        $error = 'The two passwords do not match.';
    } else {
        // Change the password and retire the token together. Either both
        // happen or neither does, so a link can never survive the password
        // it set.
        $db->beginTransaction();
        try {
            $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
               ->execute([hashPassword($pw1), $row['user_id']]);

            $db->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ?")
               ->execute([$row['id']]);

            // Any other outstanding link for this account dies with it.
            $db->prepare("UPDATE password_resets SET used_at = NOW()
                          WHERE user_id = ? AND used_at IS NULL")
               ->execute([$row['user_id']]);

            $db->commit();
            $done = true;
        } catch (Throwable $e) {
            $db->rollBack();
            $error = 'The password could not be changed. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choose a new password · UNIME Internship System</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">
</head>
<body>
<div class="auth-shell">
    <div class="auth-box">
        <div class="eyebrow">Università di Messina</div>
        <h1>Choose a new password</h1>

        <?php if ($done): ?>
            <div class="alert alert-success">
                Your password has been changed. You can sign in with it now.
            </div>
            <p class="foot-note"><a href="<?= BASE_URL ?>/login.php">Go to sign in</a></p>

        <?php elseif (!$row): ?>
            <div class="alert alert-error">
                That link is no longer valid. Reset links last
                <?= (int)PASSWORD_RESET_TTL_MINUTES ?> minutes and can be used once.
            </div>
            <p class="foot-note">
                <a href="<?= BASE_URL ?>/forgot-password.php">Request a new link</a>
            </p>

        <?php else: ?>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <p style="font-size:13px;color:#6b7280;margin-bottom:14px;">
                Setting a new password for <strong><?= htmlspecialchars($row['email']) ?></strong>.
            </p>

            <form method="POST">
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

                <label for="password">New password</label>
                <input type="password" id="password" name="password" required autofocus
                       minlength="8" autocomplete="new-password">

                <label for="password_confirm">Repeat it</label>
                <input type="password" id="password_confirm" name="password_confirm" required
                       minlength="8" autocomplete="new-password">

                <button type="submit" class="btn btn-primary">Change my password</button>
            </form>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
