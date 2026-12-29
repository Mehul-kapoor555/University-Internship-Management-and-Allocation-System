-- ============================================================================
-- 021 — Post-publication swap market
-- ============================================================================
-- The matcher produces a STABLE result: no single student and single offer can
-- both do better by pairing up. Stable does not mean nobody could be happier.
-- A group of two or three students can all be better off at once even when no
-- two of them can, by rotating seats between them.
--
-- This migration stores the planning runs that look for those rotations, the
-- rotations themselves, who is in each one, and which seats a student has
-- already refused.
--
-- Nothing here touches `allocations`. A rotation is EXECUTED by PHP, inside one
-- transaction, because it has to be transactional against the rest of the
-- application -- see includes/SwapExecutor.php.
--
-- NO ENUM WIDENING IS NEEDED for the new cycle state. academic_cycles
-- .current_state was added by migration 007 as VARCHAR(64), so SWAP_WINDOW is
-- added to the PHP definition file and nowhere else. The widen-remap-narrow
-- pattern of migrations 015 and 017 applies to workflow_states.current_state,
-- which is the LIFECYCLE machine's column and is untouched here.
--
-- Plain SQL, run once. Nothing in it is written to be re-runnable, because it
-- lands on a database whose state is known: four tables that do not exist yet.
-- ============================================================================

USE `internship_system`;


-- ---------------------------------------------------------------------------
-- One row per planning run.
--
-- Every number the report's measurements chapter needs comes out of this table,
-- which is why runtime and the two candidate counts are stored rather than only
-- displayed: a figure that exists only on a screen cannot be cited later.
-- ---------------------------------------------------------------------------
CREATE TABLE `swap_rounds` (
  `id`                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `cycle_id`           INT UNSIGNED NOT NULL,

  -- matching_rounds.id the pool was taken from. The pool is the accepted
  -- allocations of ONE matching round: earlier rounds are settled.
  `matching_round`     INT UNSIGNED NOT NULL,

  -- 1 for the first planning run in this cycle, then 2, 3 ... Capped in PHP so
  -- the plan-offer-replan loop cannot run forever.
  `run_no`             INT UNSIGNED NOT NULL,

  `tolerance_k`        INT UNSIGNED NOT NULL,       -- most positions a poster may drop
  `max_loop_size`      TINYINT UNSIGNED NOT NULL,   -- 3

  -- Which path the selection took. 'exact' is branch and bound and the answer
  -- is the best possible; 'greedy' is the fallback and is not guaranteed to be.
  `solver`             ENUM('exact','greedy') NOT NULL,

  `candidates_found`   INT UNSIGNED NOT NULL,       -- rotations before tolerance filtering
  `candidates_allowed` INT UNSIGNED NOT NULL,       -- rotations after it
  `pool_size`          INT UNSIGNED NOT NULL,       -- accepted allocations considered
  `students_helped`    INT UNSIGNED NOT NULL,       -- objective value of the chosen set
  `positions_gained`   INT UNSIGNED NOT NULL,       -- tiebreak value of the chosen set
  `runtime_ms`         INT UNSIGNED NOT NULL,

  `status`             ENUM('planned','offered','closed') NOT NULL DEFAULT 'planned',
  `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by`         INT UNSIGNED DEFAULT NULL,

  KEY `idx_cycle_run` (`cycle_id`, `run_no`),
  FOREIGN KEY (`cycle_id`)   REFERENCES `academic_cycles`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)           ON DELETE SET NULL
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- One row per proposed rotation.
--
-- A rotation is all or nothing: if any member declines, nobody moves. That is
-- not a policy choice, it is arithmetic -- the student taking a seat cannot
-- move until its holder leaves it.
-- ---------------------------------------------------------------------------
CREATE TABLE `swap_loops` (
  `id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `swap_round_id`    INT UNSIGNED NOT NULL,

  `loop_size`        TINYINT UNSIGNED NOT NULL,   -- 2 or 3
  `students_helped`  TINYINT UNSIGNED NOT NULL,   -- same as loop_size, kept for the report
  `positions_gained` INT UNSIGNED NOT NULL,
  `max_poster_drop`  INT UNSIGNED NOT NULL,       -- worst drop on any seat in this rotation

  `status`           ENUM('proposed','discarded','offered','executed','cancelled')
                     NOT NULL DEFAULT 'proposed',

  `discard_reason`   VARCHAR(255) DEFAULT NULL,   -- required when discarded
  `offered_at`       DATETIME DEFAULT NULL,
  `respond_by`       DATETIME DEFAULT NULL,       -- the deadline members answer against
  `decided_at`       DATETIME DEFAULT NULL,       -- executed or cancelled
  `cancel_reason`    VARCHAR(255) DEFAULT NULL,   -- "declined by a member" / "deadline passed"

  KEY `idx_round_status` (`swap_round_id`, `status`),
  FOREIGN KEY (`swap_round_id`) REFERENCES `swap_rounds`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- One row per student move inside a rotation.
--
-- Both sides of every move are stored: what the student thinks of the two seats
-- and what the receiving poster thinks of the two students. Without the poster
-- numbers the coordinator cannot see what a rotation costs the host, and that
-- cost is the whole reason the tolerance limit exists.
--
-- response_source is the same convention as allocations.decision_source: a real
-- answer and a generated one are always distinguishable. Not every student in a
-- demonstration logs in to answer, so the unanswered ones are simulated -- and
-- the screen says which were.
-- ---------------------------------------------------------------------------
CREATE TABLE `swap_loop_members` (
  `id`                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `swap_loop_id`      INT UNSIGNED NOT NULL,
  `position`          TINYINT UNSIGNED NOT NULL,   -- order within the rotation, 1-based

  `student_id`        INT UNSIGNED NOT NULL,
  `allocation_id`     INT UNSIGNED NOT NULL,       -- the allocation being moved
  `from_offer_id`     INT UNSIGNED NOT NULL,
  `to_offer_id`       INT UNSIGNED NOT NULL,

  `student_rank_from` INT UNSIGNED NOT NULL,       -- their own rank of the seat they hold
  `student_rank_to`   INT UNSIGNED NOT NULL,       -- their own rank of the seat they would get
  `positions_gained`  INT UNSIGNED NOT NULL,       -- from minus to

  `poster_rank_out`   INT UNSIGNED NOT NULL,       -- to_offer's rank of the student leaving it
  `poster_rank_in`    INT UNSIGNED NOT NULL,       -- to_offer's rank of this student
  `poster_drop`       INT UNSIGNED NOT NULL,       -- in minus out

  `response`          ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
  `response_source`   ENUM('student','simulated') DEFAULT NULL,
  `responded_at`      DATETIME DEFAULT NULL,

  KEY `idx_student_response` (`student_id`, `response`),
  KEY `idx_loop` (`swap_loop_id`, `position`),
  FOREIGN KEY (`swap_loop_id`)  REFERENCES `swap_loops`(`id`)        ON DELETE CASCADE,
  FOREIGN KEY (`student_id`)    REFERENCES `students`(`id`)          ON DELETE CASCADE,
  FOREIGN KEY (`allocation_id`) REFERENCES `allocations`(`id`)       ON DELETE CASCADE,
  FOREIGN KEY (`from_offer_id`) REFERENCES `internship_offers`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`to_offer_id`)   REFERENCES `internship_offers`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- The memory.
--
-- A student who declines a rotation is saying no to ONE seat, not leaving the
-- market. The pair is remembered so the planner never proposes that seat to
-- that student again in this cycle, and the student stays available for any
-- other rotation.
--
-- This is also what makes the outer loop terminate: every planning run either
-- executes a rotation or records a blocked pair, and both shrink what is left
-- to find.
-- ---------------------------------------------------------------------------
CREATE TABLE `swap_blocked_pairs` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `cycle_id`   INT UNSIGNED NOT NULL,
  `student_id` INT UNSIGNED NOT NULL,
  `offer_id`   INT UNSIGNED NOT NULL,             -- the seat they refused
  `source`     ENUM('student_declined','coordinator_discarded') NOT NULL,
  `blocked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  UNIQUE KEY `uq_blocked` (`cycle_id`, `student_id`, `offer_id`),
  FOREIGN KEY (`cycle_id`)   REFERENCES `academic_cycles`(`id`)   ON DELETE CASCADE,
  FOREIGN KEY (`student_id`) REFERENCES `students`(`id`)          ON DELETE CASCADE,
  FOREIGN KEY (`offer_id`)   REFERENCES `internship_offers`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- The cycle's own swap deadline, beside the three deadline columns migration
-- 007 already added. The swaps screen reads it to fill in the response
-- deadline, so unlike its three neighbours this one is actually used.
-- ---------------------------------------------------------------------------
ALTER TABLE `academic_cycles`
    ADD COLUMN `swap_deadline` DATETIME DEFAULT NULL AFTER `decision_deadline`;


-- ---------------------------------------------------------------------------
-- CHECK
-- ---------------------------------------------------------------------------
SHOW TABLES LIKE 'swap\_%';
SHOW COLUMNS FROM `academic_cycles` LIKE 'swap_deadline';
