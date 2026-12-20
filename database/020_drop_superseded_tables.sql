-- ============================================================================
-- 020 — Drop the three tables superseded by the two state machines
-- ============================================================================
-- Migration 001 created a generic workflow transition table, a generic audit
-- table and a generic document table, from a design in which one mechanism
-- would serve every kind of record keeping.
--
-- Three pairs of specific tables replaced them. Each state machine keeps its
-- own transition log, because a cycle transition records a guard result and a
-- placement transition records who triggered it and from where, and one table
-- serving both would have been mostly empty columns. Documents moved to a
-- table that knows about superseding. The audit table was replaced by the two
-- transition logs, which are the audit.
--
-- All three have been queried by nothing, in no PHP file and no Python file,
-- since those replacements landed. Leaving them means a reader finds three
-- tables in the schema that no code touches.
--
-- Guarded so the migration can be run again safely.
-- ============================================================================
USE `internship_system`;
SET SQL_SAFE_UPDATES = 0;

DROP TABLE IF EXISTS `workflow_transitions`;
DROP TABLE IF EXISTS `audit_log`;
DROP TABLE IF EXISTS `documents`;