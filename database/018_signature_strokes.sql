-- ============================================================================
-- 018_signature_strokes.sql
--
-- The signature stops being a picture and becomes the pen strokes themselves.
--
-- 017 stored each signature as a PNG drawn in a small box. Signing now happens
-- on the document itself: the agreement is rendered in the page with PDF.js
-- and the signer draws anywhere on it, exactly as they would on paper.
--
-- What the browser sends back is the list of strokes — the points the pen
-- passed through — in coordinates relative to the page, not pixels. The server
-- replays them onto the PDF with FPDI as real vector lines. That means:
--
--   * no transparent-PNG handling, so FPDF is enough and TCPDF is not needed
--   * no GD required for stamping
--   * the mark stays sharp at any zoom, because it is lines and not an image
--   * a few hundred bytes per signature instead of a few hundred kilobytes
--
-- Only the column changes. Everything else about lifecycle_signatures stays:
-- one row per signature, voided_at for the rejection rule, the audit intact.
--
-- Safe to run more than once.
-- ============================================================================

USE `internship_system`;

SET @has_old := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'lifecycle_signatures'
      AND COLUMN_NAME  = 'image_data'
);

SET @sql := IF(@has_old = 1,
    'ALTER TABLE `lifecycle_signatures`
       CHANGE `image_data` `stroke_data` LONGTEXT NOT NULL',
    'SELECT ''stroke_data already in place — nothing to do'' AS note'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;


-- ---------------------------------------------------------------------------
-- Any signature captured under 017 is a PNG data URI, which the stamper cannot
-- replay. There will be at most a handful from testing. Void them rather than
-- delete them: the audit should still show that someone signed and when, and
-- voided is exactly what the rejection rule already means.
-- ---------------------------------------------------------------------------
UPDATE `lifecycle_signatures`
SET `voided_at` = NOW()
WHERE `voided_at` IS NULL
  AND `stroke_data` LIKE 'data:image%';


-- ---------------------------------------------------------------------------
-- CHECK
-- ---------------------------------------------------------------------------
SHOW COLUMNS FROM `lifecycle_signatures` LIKE 'stroke_data';
SELECT id, workflow_id, role, signer_name, signed_at, voided_at
FROM `lifecycle_signatures` ORDER BY id DESC;
