-- ============================================================================
-- 022 — Skill-based eligibility, the cycle's own offer set, and preferences
-- ============================================================================
-- Six changes, all structural. They belong in one migration because they are
-- one decision: eligibility stops being about credits and programmes and
-- becomes about skills, and a cycle stops guessing which offers belong to it.
--
--   1. `cycle_offers`               — the cycle owns an explicit set of offers
--   2. `eligibility_snapshot`       — the verdict, frozen per cycle
--   3. `student_preference_profile` — what a student actually wants
--   4. `internship_offers.status`   — 'archived' becomes 'rejected', and
--                                     approving an offer no longer makes it live
--   5. `internship_offers.rejection_reason` — the reason is stored, not just sent
--   6. The four NLP score caches are cleared, ONCE
--
-- NOTHING HERE TOUCHES THE CYCLE STATE MACHINE. academic_cycles.current_state
-- is VARCHAR(64) (migration 007), so no state names are stored as an ENUM and
-- none need widening.
--
-- NOTHING HERE TOUCHES `eligibility`. That table stays exactly as migration 001
-- defines it: a scratch cache the recommendation engine owns and rewrites on
-- every run. The frozen verdict lives in `eligibility_snapshot` instead -- see
-- STEP 3 for why it cannot live in `eligibility`.
--
-- WHY THE OFFER SET HAS TO BE A TABLE. Until now "which offers are in this
-- cycle" was answered by `status = 'open'`, which is a global flag with no
-- idea a cycle exists. So an offer approved halfway through a cycle silently
-- joined it -- it got scored, it showed up in lists, and the integrity checks
-- counted its empty seats as a reason to run another matching round. A cycle
-- has to be able to say "these offers, and no others".
--
-- EVERY STEP IS GUARDED. A migration that stops halfway leaves a schema the
-- code expects to be whole, and phpMyAdmin halts the whole file at the first
-- error. Every ADD and every CREATE below checks first, so running this file
-- twice is a no-op rather than a pile of "duplicate column" failures. Same
-- pattern as migrations 016, 017 and 019.
-- ============================================================================

USE internship_system;
SET SQL_SAFE_UPDATES = 0;


-- ---------------------------------------------------------------------------
-- STEP 1 — the cycle's offer set.
--
-- One row means: this offer belongs to this cycle. The set is filled when
-- applications open, and added to only while they are still open. An offer
-- that goes live after that waits for the next cycle.
--
-- `added_at` is not decoration. Offers join a cycle at two different moments --
-- the whole batch when applications open, and one at a time when an offer goes
-- live during the window. Without the timestamp those are indistinguishable
-- afterwards, and the information cannot be reconstructed once the rows exist.
-- It fills itself on INSERT, so no code has to know about it.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `cycle_offers` (
  `id`        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `cycle_id`  INT UNSIGNED NOT NULL,
  `offer_id`  INT UNSIGNED NOT NULL,
  `added_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_cycle_offer` (`cycle_id`, `offer_id`),
  INDEX `idx_cycle_offers_cycle` (`cycle_id`),
  INDEX `idx_cycle_offers_offer` (`offer_id`),
  FOREIGN KEY (`cycle_id`) REFERENCES `academic_cycles`(`id`)   ON DELETE CASCADE,
  FOREIGN KEY (`offer_id`) REFERENCES `internship_offers`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- STEP 2 — do not break a cycle that is already running.
--
-- A cycle mid-flight right now has no rows in the new table, so every one of
-- its offers would vanish from it the moment the code starts reading
-- `cycle_offers`. Give that cycle the offers it is already working with.
--
-- ONLY THE ACTIVE CYCLE. An earlier version of this migration had no
-- `is_active` filter, so it matched every cycle that was not in one of the
-- three excluded states and handed each of them the full set of open offers.
-- On a database with a couple of abandoned mid-flight cycles that produced
-- rows for cycles nothing will ever read again. Exactly one cycle is ever in
-- charge, and it is the one `is_active` marks.
--
-- DRAFT has not opened applications yet, so it gets its set the normal way.
-- CANCELLED and FINAL_PUBLICATION are finished and nothing reads their set.
--
-- INSERT IGNORE because the unique key makes a second run a no-op.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `cycle_offers` (`cycle_id`, `offer_id`)
SELECT c.`id`, o.`id`
  FROM `academic_cycles` c
  CROSS JOIN `internship_offers` o
 WHERE o.`status` = 'open'
   AND c.`is_active` = 1
   AND c.`current_state` NOT IN ('DRAFT', 'CANCELLED', 'FINAL_PUBLICATION');


-- ---------------------------------------------------------------------------
-- STEP 3 — the eligibility snapshot.
--
-- WHY THIS IS A SEPARATE TABLE AND NOT A COLUMN ON `eligibility`.
--
-- The obvious move is to add `cycle_id` to `eligibility` and call the cache a
-- snapshot. It does not work, and the reason is worth writing down so nobody
-- tries it again.
--
-- `recommendation_engine.py` opens its write with
--
--     DELETE FROM eligibility WHERE student_id = %s
--
-- and then rewrites that student's rows. It does this on profile save, on a
-- student's first visit to the offers page, on Refresh, at the close of
-- applications, and -- once go-live exists -- every time an offer goes live.
-- Adding a cycle to the delete does not help: it still deletes THIS cycle's
-- rows. A table the engine rewrites as a matter of routine cannot be the thing
-- that freezes a decision.
--
-- So `eligibility` stays what it is, and the frozen verdict lives here.
--
-- WHAT THIS TABLE IS FOR. At the close of applications the validation pass
-- writes one row per student-and-offer pair for that cycle. From that moment
-- nothing in the cycle recomputes eligibility: rankings, the matcher and the
-- results pages all read the snapshot. A student who removes a skill in April
-- cannot retroactively disqualify themselves from a placement they won in
-- March, and the timestamp says when the verdict was taken.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `eligibility_snapshot` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `cycle_id`    INT UNSIGNED NOT NULL,
  `student_id`  INT UNSIGNED NOT NULL,
  `offer_id`    INT UNSIGNED NOT NULL,
  `is_eligible` TINYINT(1) NOT NULL,
  `reason`      VARCHAR(255) DEFAULT NULL,
  `checked_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_elig_snap` (`cycle_id`, `student_id`, `offer_id`),
  INDEX `idx_snap_student` (`student_id`),
  INDEX `idx_snap_offer`   (`offer_id`),
  FOREIGN KEY (`cycle_id`)   REFERENCES `academic_cycles`(`id`)   ON DELETE CASCADE,
  FOREIGN KEY (`student_id`) REFERENCES `students`(`id`)          ON DELETE CASCADE,
  FOREIGN KEY (`offer_id`)   REFERENCES `internship_offers`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- STEP 4 — what a student actually wants.
--
-- Scoring used to include a "preference" term that read only the offer: it
-- gave every offer the same bonus for being paid, remote or short. Every
-- student therefore got the identical bonus, which makes it a statement about
-- the offer and not a match with anybody.
--
-- This table is the missing half. One row per student. Every answer defaults
-- to 'any', so a student who never fills the form in is neutral everywhere
-- rather than penalised.
--
-- FOUR QUESTIONS, NOT FIVE. An earlier version had a `duration` column for a
-- "shorter or longer placement" question. It is gone. `duration_months` stays
-- on the offer as information, but nothing scores on it -- the old
-- preference_alignment term was its only reader, and that term is being
-- deleted. A column nothing reads is a column that misleads.
--
-- `preferred_city` is only meaningful when `work_mode = 'onsite'`. The form
-- asks for it only then, and the scoring reads it only then.
--
-- `domain_1` and `domain_2` are matched against `internship_offers.domain`,
-- which is free text. The form therefore offers a FIXED list rather than a
-- text box -- "Cloud" and "Cloud Computing" and "cloud" would never match.
-- The six values are the domains this seed actually uses (see STEP 7).
--
-- NOT TO BE CONFUSED WITH `student_preferences`, which already exists and
-- means something else entirely -- that is the student's ranked list of offers
-- for the matcher.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `student_preference_profile` (
  `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `student_id`     INT UNSIGNED NOT NULL,
  `pay`            ENUM('required','preferred','any') NOT NULL DEFAULT 'any',
  `work_mode`      ENUM('onsite','remote','any')      NOT NULL DEFAULT 'any',
  `preferred_city` VARCHAR(200) DEFAULT NULL,       -- only read when work_mode = 'onsite'
  `setting`        ENUM('company','research','any')  NOT NULL DEFAULT 'any',
  `domain_1`       VARCHAR(150) DEFAULT NULL,       -- matched against internship_offers.domain
  `domain_2`       VARCHAR(150) DEFAULT NULL,
  `updated_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_student_pref_profile` (`student_id`),
  FOREIGN KEY (`student_id`) REFERENCES `students`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;


-- ---------------------------------------------------------------------------
-- STEP 5 — widen the offer status to the OLD names plus the NEW ones, so that
--          step 6 has somewhere to write.
--
-- Safe to re-run: this is a MODIFY, not an ADD, so it simply restates the
-- column whatever it currently holds.
-- ---------------------------------------------------------------------------
ALTER TABLE `internship_offers`
  MODIFY COLUMN `status` ENUM(
    'draft','open','closed','archived',
    'approved','rejected'
  ) NOT NULL DEFAULT 'draft';


-- ---------------------------------------------------------------------------
-- STEP 6 — rename the rows still sitting on the old name.
--
-- 'archived' was only ever written in one place: the reject branch of
-- admin/offer-detail.php. There is no retirement flow and never was, so every
-- archived row in the database is a rejected offer and says so on screen
-- already. This renames the value to the thing it has always meant.
--
-- On a second run this matches nothing, which is correct.
-- ---------------------------------------------------------------------------
UPDATE `internship_offers` SET `status` = 'rejected'
  WHERE `status` = 'archived';


-- ---------------------------------------------------------------------------
-- STEP 7 — narrow the column to the five statuses an offer can really hold.
--
--   draft     posted, waiting for the coordinator to read it
--   approved  the coordinator said yes -- but students cannot see it yet
--   open      live: in a student portal, and scored
--   closed    every seat taken
--   rejected  the coordinator said no, with a reason
--
-- 'approved' is new and it is the point of the change. Approving an offer and
-- putting it in front of students used to be the same click, which meant an
-- offer reached students the instant it was approved, whatever the cycle was
-- doing. They are two steps now.
-- ---------------------------------------------------------------------------
ALTER TABLE `internship_offers`
  MODIFY COLUMN `status` ENUM(
    'draft',
    'approved',
    'open',
    'closed',
    'rejected'
  ) NOT NULL DEFAULT 'draft';


-- ---------------------------------------------------------------------------
-- STEP 8 — store the rejection reason.
--
-- The coordinator is already made to give one: admin/offer-detail.php refuses
-- a rejection without it. But the reason only ever went into the notification
-- text, so the review queue shows "Rejected" with nothing beside it and the
-- reason is gone if the poster clears the message.
--
-- `students`.`rejection_reason` has done this for registrations since
-- migration 003. Same column, same type, same job.
--
-- Guarded, so a second run says so rather than failing.
-- ---------------------------------------------------------------------------
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME   = 'internship_offers'
    AND COLUMN_NAME  = 'rejection_reason'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `internship_offers`
     ADD COLUMN `rejection_reason` TEXT DEFAULT NULL AFTER `status`',
  'SELECT ''internship_offers.rejection_reason already present'' AS note'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- ---------------------------------------------------------------------------
-- STEP 9 — close the domain vocabulary.
--
-- The student preference form offers a fixed list of domains, and it has to be
-- a list the offers actually use. The seed writes EIGHT distinct strings into
-- `internship_offers.domain`; two of them appear on no student's list, so
-- those two offers could never match anybody's stated interest no matter what
-- they answered.
--
--   'Mobile Development' -> 'Web Development'
--       The Tourism App offer requires JavaScript, TypeScript and HTML. It is
--       a web offer with a mobile title, and the required skills are the
--       honest description of it.
--
--   'DevOps' -> 'Cloud Computing'
--       Same work as the Storm Reply cloud-native offer, which already uses
--       that domain.
--
-- That leaves the six the form offers:
--   Artificial Intelligence · Cloud Computing · Cybersecurity ·
--   Data Science · Software Engineering · Web Development
--
-- Matched with LIKE on the title prefix rather than on the full string,
-- because the titles contain an em dash and an exact match is one bad
-- copy-paste away from silently updating nothing.
-- ---------------------------------------------------------------------------
UPDATE `internship_offers`
   SET `domain` = 'Web Development'
 WHERE `title` LIKE 'Mobile Developer Intern%';

UPDATE `internship_offers`
   SET `domain` = 'Cloud Computing'
 WHERE `title` LIKE 'DevOps Engineer Intern%';


-- ===========================================================================
-- STEP 10 — ONE-TIME RESET OF THE SCORE CACHES
--
-- *** SKIP THIS BLOCK IF YOU ARE RE-RUNNING 022 ON A WORKING DATABASE. ***
-- Everything above is safe to run twice. This block is not: it throws away
-- current scores and forces one full rescore.
--
-- WHY IT HAS TO HAPPEN ONCE. Every row in these four tables was computed under
-- the OLD eligibility rule (per-offer min_cfu, capacity, programme) and the OLD
-- scoring formula (coverage, academic_fit, preference_alignment). The overhaul
-- changes the question those rows answer, and nothing in the system knows the
-- question changed.
--
-- Worse, `auto_ranking.php` decides whether to score a student by asking
-- whether they have ANY row in `eligibility`. Left alone, it finds the old rows,
-- says "already scored", and skips -- so the database would keep serving
-- pre-overhaul numbers indefinitely, with no error and no symptom anywhere.
--
-- WHY IT IS SAFE. All four are pure engine output. No person entered anything
-- into them and no decision is stored in them. `recommendation_engine.py`
-- rebuilds every one of them for a student on its next run.
--
-- WHY IT IS NOT A RECURRING COST. `close_applications` scores a student only
-- when they have zero rows in `eligibility`. After this, everyone has zero, so
-- everyone is scored once -- and that scoring writes the rows back. From the
-- next close onward the probe says skip for everyone, permanently. Behaviour
-- returns to exactly what it is today, with new numbers.
--
-- Expect the first `close_applications` after this to take roughly 30 seconds
-- instead of 5, for 30 students. `engine_runner.php` already allows 600.
-- ===========================================================================
DELETE FROM `recommendation_scores`;
DELETE FROM `similarity_scores`;
DELETE FROM `competency_gaps`;
DELETE FROM `eligibility`;


-- ---------------------------------------------------------------------------
-- CHECK
-- ---------------------------------------------------------------------------
SHOW TABLES LIKE 'cycle_offers';
SHOW TABLES LIKE 'eligibility_snapshot';
SHOW TABLES LIKE 'student_preference_profile';

-- Five statuses, no 'archived'.
SHOW COLUMNS FROM `internship_offers` LIKE 'status';
SHOW COLUMNS FROM `internship_offers` LIKE 'rejection_reason';

-- `eligibility` must be UNCHANGED from migration 001: no cycle_id.
SHOW COLUMNS FROM `eligibility`;

-- No `duration` column on the preference profile.
SHOW COLUMNS FROM `student_preference_profile`;

-- Exactly six distinct domains, and the counts behind them.
SELECT `domain`, COUNT(*) AS offers
  FROM `internship_offers`
 GROUP BY `domain`
 ORDER BY `domain`;

-- The offer set: one row per open offer, for the active cycle only.
SELECT COUNT(*) AS cycle_offer_rows FROM `cycle_offers`;