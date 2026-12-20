-- ============================================================================
-- 017_signature_chain.sql
--
-- Turns the agreement into a document that four people sign in turn.
--
-- The chain is:   student -> supervisor -> academic tutor -> coordinator
--
-- "Supervisor" here means whoever posted the offer: a professor for a research
-- offer, a company for a company offer. It is NOT the academic tutor. That
-- distinction is the reason for the one state rename below — the old name
-- awaiting_prof_approval meant the TUTOR, which would have sat confusingly
-- next to a new supervisor state.
--
-- Everything in the FSM is named "approval", never "signature": a signature IS
-- an approval, and one word for one idea keeps the definition readable.
--
-- Three changes:
--   1. one new state, one renamed state
--   2. lifecycle_signatures — one row per signature gathered
--   3. generated_documents.superseded_at — one live document, archive behind it
--
-- Safe to run more than once.
-- ============================================================================

USE `internship_system`;

-- ---------------------------------------------------------------------------
-- STEP 1 — widen the state column to the old names plus the new ones.
-- ---------------------------------------------------------------------------
ALTER TABLE `workflow_states`
  MODIFY `current_state` ENUM(
    'allocated','doc_pending','awaiting_prof_approval','awaiting_coord_approval',
    'active','final_docs','awaiting_final_approval','revising','rejected','closed',
    'awaiting_supervisor_approval','awaiting_tutor_approval'
  ) NOT NULL DEFAULT 'allocated';


-- ---------------------------------------------------------------------------
-- STEP 2 — rename. awaiting_prof_approval always meant the academic tutor.
-- ---------------------------------------------------------------------------
UPDATE `workflow_states` SET `current_state` = 'awaiting_tutor_approval'
  WHERE `current_state` = 'awaiting_prof_approval';

UPDATE `lifecycle_transitions` SET `from_state` = 'awaiting_tutor_approval'
  WHERE `from_state` = 'awaiting_prof_approval';
UPDATE `lifecycle_transitions` SET `to_state` = 'awaiting_tutor_approval'
  WHERE `to_state` = 'awaiting_prof_approval';


-- ---------------------------------------------------------------------------
-- STEP 3 — narrow to exactly the eleven states the machine defines.
-- ---------------------------------------------------------------------------
ALTER TABLE `workflow_states`
  MODIFY `current_state` ENUM(
    'allocated',
    'doc_pending',
    'awaiting_supervisor_approval',
    'awaiting_tutor_approval',
    'awaiting_coord_approval',
    'active',
    'final_docs',
    'awaiting_final_approval',
    'revising',
    'rejected',
    'closed'
  ) NOT NULL DEFAULT 'allocated';


-- ---------------------------------------------------------------------------
-- STEP 4 — the signatures themselves.
--
-- image_data holds the drawn mark as a base64 PNG data URI. These are a few
-- kilobytes each and are an ingredient of the document rather than a document
-- in their own right, so they live here and not on disk.
--
-- voided_at is the heart of the rejection rule: when any approver sends the
-- placement back, every signature gathered so far is VOIDED, not deleted. A
-- signature must never sit on a document that changed after it was given, and
-- the voided rows keep the audit trail honest about what was signed and when.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lifecycle_signatures` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `workflow_id` INT UNSIGNED NOT NULL,
  `role`        ENUM('student','supervisor','tutor','coordinator') NOT NULL,
  `user_id`     INT UNSIGNED DEFAULT NULL,
  `signer_name` VARCHAR(200) NOT NULL,
  `image_data`  LONGTEXT NOT NULL,
  `signed_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `voided_at`   DATETIME DEFAULT NULL,
  KEY `idx_wf_live` (`workflow_id`, `voided_at`),
  FOREIGN KEY (`workflow_id`) REFERENCES `workflow_states`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`)     REFERENCES `users`(`id`)           ON DELETE SET NULL
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- STEP 5 — one live document, an archive behind it.
--
-- The agreement is re-rendered every time a signature is added, because Dompdf
-- builds PDFs from HTML and cannot edit one. The live file keeps the same path
-- so links never break; the copy it replaced is moved into
-- storage/documents/archive/ and its row is marked superseded here.
--
-- Pages show only rows where superseded_at IS NULL.
-- ---------------------------------------------------------------------------
SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'generated_documents'
      AND COLUMN_NAME  = 'superseded_at'
);

SET @sql := IF(@col = 0,
    'ALTER TABLE `generated_documents`
       ADD COLUMN `superseded_at` DATETIME DEFAULT NULL AFTER `created_at`',
    'SELECT ''superseded_at already exists — nothing to do'' AS note'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;


-- ---------------------------------------------------------------------------
-- CHECK
-- ---------------------------------------------------------------------------
SHOW COLUMNS FROM `workflow_states` LIKE 'current_state';
SHOW TABLES LIKE 'lifecycle_signatures';
SHOW COLUMNS FROM `generated_documents` LIKE 'superseded_at';
