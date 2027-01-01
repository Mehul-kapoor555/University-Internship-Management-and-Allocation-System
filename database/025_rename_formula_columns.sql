-- ============================================================================
-- Migration 025 — rename the columns named after deleted formula terms
-- ============================================================================
--
-- Run order: after 024. Safe to run more than once.
--
-- WHY
--
-- A9 and A10 replace the scoring terms. Four of the old term names survive only
-- as column names, and after the rewrite each one holds a value that has nothing
-- to do with what its name says:
--
--   coverage          "how many required skills does the student have"
--                     Dead under the new gate: every eligible student has all of
--                     them, so it was 1.0000 for everybody. The column now holds
--                     skill_depth - how far ABOVE each minimum they sit.
--
--   coverage_score    same thing, poster side.
--
--   academic_score    held academic_fit, which divided by the offer's min_cfu.
--                     With that constant at 90 the term could not tell offers
--                     apart. The column now holds academic_affinity - grades
--                     weighted by how related each exam is to THIS offer.
--
--   recency_score     held "how recently did this person apply", which rewarded
--                     applying late and is deleted outright. The column now holds
--                     distinctiveness - how scarce this applicant's skills are
--                     inside this offer's own applicant pool.
--
-- recency_score is the one that mattered most. A column called "recency" holding
-- a scarcity measure is not a tidiness problem, it is a trap for whoever reads
-- it next.
--
-- `semantic_score` is NOT renamed. That term survives the rewrite unchanged, so
-- its name was never wrong. The `_score` suffix is kept on the three renames so
-- they stay consistent with `final_score` beside them.
--
-- NO DATA RISK
--
-- RENAME COLUMN keeps the data; nothing is dropped or retyped. And
-- `applicant_rankings` is emptied at the start of every cycle by
-- resetDerivedStateForNewCycle(), so even its contents are disposable.
-- ============================================================================

USE internship_system;

-- ----------------------------------------------------------------------------
-- Each rename is wrapped in the same guard: do it only if the old name is still
-- there. A second run finds the new name already in place and does nothing,
-- rather than failing with "Unknown column" and halting the rest of the file.
-- ----------------------------------------------------------------------------

-- 1. similarity_scores.coverage -> skill_depth
SET @sql = (
  SELECT IF(COUNT(*) > 0,
    'ALTER TABLE `similarity_scores` RENAME COLUMN `coverage` TO `skill_depth`',
    'SELECT "skip: similarity_scores.coverage already renamed" AS note')
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name   = 'similarity_scores'
    AND column_name  = 'coverage'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. applicant_rankings.coverage_score -> skill_depth_score
SET @sql = (
  SELECT IF(COUNT(*) > 0,
    'ALTER TABLE `applicant_rankings` RENAME COLUMN `coverage_score` TO `skill_depth_score`',
    'SELECT "skip: coverage_score already renamed" AS note')
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name   = 'applicant_rankings'
    AND column_name  = 'coverage_score'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3. applicant_rankings.academic_score -> academic_affinity_score
SET @sql = (
  SELECT IF(COUNT(*) > 0,
    'ALTER TABLE `applicant_rankings` RENAME COLUMN `academic_score` TO `academic_affinity_score`',
    'SELECT "skip: academic_score already renamed" AS note')
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name   = 'applicant_rankings'
    AND column_name  = 'academic_score'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 4. applicant_rankings.recency_score -> distinctiveness_score
SET @sql = (
  SELECT IF(COUNT(*) > 0,
    'ALTER TABLE `applicant_rankings` RENAME COLUMN `recency_score` TO `distinctiveness_score`',
    'SELECT "skip: recency_score already renamed" AS note')
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name   = 'applicant_rankings'
    AND column_name  = 'recency_score'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- The old column comments described the old terms. Left behind they would say
-- the opposite of what the column now holds.
-- ----------------------------------------------------------------------------
ALTER TABLE `similarity_scores`
  MODIFY `skill_depth` DECIMAL(5,4) NOT NULL
  COMMENT 'skill_depth: headroom above each required minimum, plus preferred skills held';


-- ============================================================================
-- CHECK — run these after the file.
-- ============================================================================

-- 1. The new names are in place. Expect exactly these 4 rows:
--      applicant_rankings  academic_affinity_score
--      applicant_rankings  distinctiveness_score
--      applicant_rankings  skill_depth_score
--      similarity_scores   skill_depth
SELECT table_name, column_name
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND column_name IN ('skill_depth', 'skill_depth_score',
                      'academic_affinity_score', 'distinctiveness_score')
ORDER BY table_name, column_name;

-- 2. No old name survives anywhere. Expect: 0 rows.
SELECT table_name, column_name
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND column_name IN ('coverage', 'coverage_score', 'academic_score', 'recency_score');

-- 3. semantic_score is untouched. Expect: 1 row, applicant_rankings.
SELECT table_name, column_name
FROM information_schema.columns
WHERE table_schema = DATABASE() AND column_name = 'semantic_score';
