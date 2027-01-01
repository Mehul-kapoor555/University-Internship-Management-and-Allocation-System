-- ============================================================================
-- Migration 024 — drop `eligibility_snapshot`
-- ============================================================================
--
-- Run order: after 022 and 023. Safe to run more than once.
--
-- WHY THIS TABLE IS GOING AWAY
--
-- 022 created `eligibility_snapshot` to freeze each student's eligibility
-- verdicts at the moment applications closed, so that a skill edited afterwards
-- could not change the answers the matching had already been built on.
--
-- Decision D-13 solved the same problem without a table: once applications
-- close, the student side is read-only. Skills cannot change after the close,
-- so the verdicts in `eligibility` cannot go stale, so there is nothing to keep
-- a frozen copy of.
--
-- The table was created and never written to. It holds no rows, nothing reads
-- it, and no foreign key points at it, so dropping it loses nothing. Its own
-- foreign keys point outward at academic_cycles, students and internship_offers
-- and go with it.
--
-- Leaving it would mean an empty table that looks like a feature, which is
-- exactly the kind of thing already listed under the audit's dead-weight
-- findings. Better gone.
-- ============================================================================

USE internship_system;

-- `IF EXISTS` so a second run is a no-op rather than an error, and so this file
-- is safe on a database where 022 was never applied.
DROP TABLE IF EXISTS `eligibility_snapshot`;


-- ============================================================================
-- CHECK — run these after the file. Both should come back as shown.
-- ============================================================================

-- 1. The table is gone. Expect: 0
SELECT COUNT(*) AS eligibility_snapshot_should_be_0
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name   = 'eligibility_snapshot';

-- 2. The live cache is untouched and still holds its rows. Expect: the same
--    number you had before running this file (480 once every student is scored
--    against every offer; fewer while some students have never been scored).
SELECT COUNT(*) AS eligibility_rows_unchanged FROM eligibility;

-- 3. The cycle's offer set is untouched. Expect: 16
SELECT COUNT(*) AS cycle_offers_unchanged FROM cycle_offers;
