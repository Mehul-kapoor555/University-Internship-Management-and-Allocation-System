-- ============================================================================
-- 015_lifecycle_tables.sql
--
-- Brings the DATABASE into line with the internship lifecycle state machine.
--
-- The engine (includes/LifecycleStateMachine.php) writes to three tables that
-- no migration in this repository ever created:
--     lifecycle_transitions   the per-placement audit trail
--     form_submissions        every Google-Forms webhook arrival
--     generated_documents     agreements, notices, certificates
--
-- It also drives workflow_states.current_state through ten state names, three
-- of which were never legal values of that ENUM:
--     awaiting_prof_approval, awaiting_coord_approval, awaiting_final_approval
-- The ENUM still carried the older names prof_approval, coord_approval and
-- midterm instead.
--
-- Every statement here is safe to run more than once. If a table already
-- exists it is left alone; the ENUM work is a remap followed by a rewrite, so
-- repeating it changes nothing.
--
-- RUN THE STATEMENTS IN ORDER. Do not reorder steps 2, 3 and 4: the ENUM has
-- to be widened before the old rows can be renamed into the new names.
-- ============================================================================

USE `internship_system`;

-- ---------------------------------------------------------------------------
-- STEP 1 — the three missing tables.
-- ---------------------------------------------------------------------------

-- The audit trail. One row per fired transition. triggered_by is NULLABLE
-- because a webhook transition has no user behind it (the old, unused
-- workflow_transitions table declared it NOT NULL, which is why the engine
-- could never have written there).
CREATE TABLE IF NOT EXISTS `lifecycle_transitions` (
  `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `workflow_id`    INT UNSIGNED NOT NULL,
  `from_state`     VARCHAR(40) NOT NULL,
  `to_state`       VARCHAR(40) NOT NULL,
  `transition`     VARCHAR(40) NOT NULL,
  `triggered_by`   INT UNSIGNED DEFAULT NULL,
  `trigger_source` VARCHAR(20)  NOT NULL DEFAULT 'user',   -- user | webhook | system
  `comment`        TEXT,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_workflow` (`workflow_id`),
  FOREIGN KEY (`workflow_id`)  REFERENCES `workflow_states`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`triggered_by`) REFERENCES `users`(`id`)           ON DELETE SET NULL
) ENGINE=InnoDB;

-- Every form arrival, valid or not yet actionable. The FINAL_DOCS join is
-- answered by counting DISTINCT form_kind rows here, so nothing may be
-- deleted from this table.
CREATE TABLE IF NOT EXISTS `form_submissions` (
  `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `workflow_id`  INT UNSIGNED NOT NULL,
  `form_kind`    VARCHAR(40)  NOT NULL,
  `submitted_by` VARCHAR(255) DEFAULT NULL,
  `payload`      TEXT,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_workflow_kind` (`workflow_id`, `form_kind`),
  FOREIGN KEY (`workflow_id`) REFERENCES `workflow_states`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Documents produced by on-entry actions. file_path is the absolute path the
-- PdfGenerator wrote to; the pages link to it as
-- storage/documents/<basename>.
CREATE TABLE IF NOT EXISTS `generated_documents` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `workflow_id` INT UNSIGNED NOT NULL,
  `doc_type`    VARCHAR(40)  NOT NULL,
  `file_path`   VARCHAR(500) NOT NULL,
  `format`      VARCHAR(10)  NOT NULL DEFAULT 'pdf',
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_workflow` (`workflow_id`),
  FOREIGN KEY (`workflow_id`) REFERENCES `workflow_states`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- STEP 2 — widen the state column to the OLD names plus the NEW ones, so that
--          step 3 has somewhere to write.
-- ---------------------------------------------------------------------------
ALTER TABLE `workflow_states`
  MODIFY `current_state` ENUM(
    'allocated','doc_pending','prof_approval','coord_approval',
    'active','midterm','final_docs','closed','revising','rejected',
    'awaiting_prof_approval','awaiting_coord_approval','awaiting_final_approval'
  ) NOT NULL DEFAULT 'allocated';


-- ---------------------------------------------------------------------------
-- STEP 3 — rename any rows still sitting on an old name.
--          (In practice there are none: the lifecycle could never leave
--          'allocated', because the Begin documentation button never rendered.
--          These run anyway so the migration is correct on any database.)
-- ---------------------------------------------------------------------------
UPDATE `workflow_states` SET `current_state` = 'awaiting_prof_approval'
  WHERE `current_state` = 'prof_approval';

UPDATE `workflow_states` SET `current_state` = 'awaiting_coord_approval'
  WHERE `current_state` = 'coord_approval';

-- 'midterm' has no counterpart in the state machine; the placement is simply
-- running, which is what 'active' means.
UPDATE `workflow_states` SET `current_state` = 'active'
  WHERE `current_state` = 'midterm';


-- ---------------------------------------------------------------------------
-- STEP 4 — narrow the column to exactly the ten states the machine defines.
--          After this, the column cannot hold a state the FSM does not know.
-- ---------------------------------------------------------------------------
ALTER TABLE `workflow_states`
  MODIFY `current_state` ENUM(
    'allocated',
    'doc_pending',
    'awaiting_prof_approval',
    'awaiting_coord_approval',
    'active',
    'final_docs',
    'awaiting_final_approval',
    'revising',
    'rejected',
    'closed'
  ) NOT NULL DEFAULT 'allocated';


-- ---------------------------------------------------------------------------
-- CHECK — all three tables listed, and the ENUM showing the ten state names.
-- ---------------------------------------------------------------------------
SHOW TABLES LIKE 'lifecycle_transitions';
SHOW TABLES LIKE 'form_submissions';
SHOW TABLES LIKE 'generated_documents';
SHOW COLUMNS FROM `workflow_states` LIKE 'current_state';
