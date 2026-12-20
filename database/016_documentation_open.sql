-- ============================================================================
-- 016_documentation_open.sql
--
-- Hands the start of the paperwork to the student.
--
-- Until now the coordinator fired begin_documentation once per placement. The
-- student could not start their own internship paperwork — the one party with
-- the most at stake was the only one who could never move their placement.
--
-- The trigger on begin_documentation moves to 'student', which on its own
-- would leave a dead button: documentation cannot begin before the placement
-- has an academic tutor, because the next state emails that tutor. So the
-- coordinator keeps one gate, at cycle level rather than per placement:
--
--     coordinator opens documentation for the cycle  (once, after tutors)
--         -> every student in that cycle gets a live "Start my paperwork"
--
-- This column is that gate. A new cycle starts closed, which is what DEFAULT 0
-- gives it — admin/cycle-control.php names its columns on INSERT, so every
-- cycle created from now on picks this up with no change there.
--
-- Safe to run more than once: the ADD is guarded by a check, so a second run
-- is a no-op rather than a duplicate-column error.
-- ============================================================================

USE `internship_system`;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'academic_cycles'
      AND COLUMN_NAME  = 'documentation_open'
);

SET @sql := IF(@col = 0,
    'ALTER TABLE `academic_cycles`
       ADD COLUMN `documentation_open` TINYINT(1) NOT NULL DEFAULT 0
       AFTER `is_active`',
    'SELECT ''documentation_open already exists — nothing to do'' AS note'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;


-- ---------------------------------------------------------------------------
-- Any cycle whose placements have already moved past 'allocated' plainly had
-- its documentation opened under the old rules. Mark those open so an
-- in-flight cycle does not stall when this migration lands.
-- ---------------------------------------------------------------------------
UPDATE `academic_cycles` c
SET c.documentation_open = 1
WHERE EXISTS (
    SELECT 1
    FROM workflow_states w
    JOIN allocations a     ON a.id = w.allocation_id
    JOIN matching_rounds r ON r.id = a.round_id
    WHERE r.cycle_id = c.id
      AND w.current_state <> 'allocated'
);


-- ---------------------------------------------------------------------------
-- CHECK — the column, and which cycles are open.
-- ---------------------------------------------------------------------------
SHOW COLUMNS FROM `academic_cycles` LIKE 'documentation_open';
SELECT id, name, is_active, documentation_open FROM `academic_cycles` ORDER BY id DESC;
