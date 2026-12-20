-- ===========================================================================
-- 019 — real email delivery and password reset
-- ===========================================================================
--
--   1. sent_emails.delivered_to — where a message actually went.
--
--      Every message is delivered to one real mailbox because the seeded
--      accounts carry placeholder addresses. to_email keeps saying who the
--      message was for; delivered_to records where it landed. Without both,
--      the Email log would have to lie about one of them.
--
--   2. password_resets — the one feature that cannot work without real email.
--
--      A user who cannot log in cannot read an inbox inside the application,
--      so the reset link has to leave the building. Tokens are stored hashed:
--      the plain token exists only in the email. A leaked database therefore
--      yields no usable reset links.
--
-- Safe to run twice. Guarded against the column and table already existing.
-- ===========================================================================

USE `internship_system`;
SET SQL_SAFE_UPDATES = 0;


-- --- 1. Where a message was actually delivered -----------------------------
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME   = 'sent_emails'
    AND COLUMN_NAME  = 'delivered_to'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `sent_emails`
     ADD COLUMN `delivered_to` VARCHAR(255) DEFAULT NULL AFTER `to_name`',
  'SELECT "sent_emails.delivered_to already present" AS note'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- --- 2. Password reset tokens ----------------------------------------------
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id`    INT UNSIGNED NOT NULL,

  -- SHA-256 of the token that went out in the email. The plain token is
  -- never stored, so this table cannot be used to reset anyone's password.
  `token_hash` CHAR(64) NOT NULL,

  `expires_at` DATETIME NOT NULL,
  `used_at`    DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_ip` VARCHAR(45) DEFAULT NULL,

  UNIQUE KEY `uq_token` (`token_hash`),
  KEY `idx_user_live` (`user_id`, `used_at`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;
