-- ============================================================================
-- 023 — Seeded student preferences
-- ============================================================================
-- The preference profile table is created by migration 022, which runs after
-- the seed in 006. So the seeded answers cannot live in 006 -- the table does
-- not exist yet when that file runs. They live here instead.
--
-- One row per student. These are the answers a student gives on their profile
-- page: whether the placement has to be paid, on-site or remote and where, a
-- company or a research group, and up to two domains they are interested in.
--
-- FOUR QUESTIONS. An earlier version of this file also seeded a `duration`
-- answer. That question is gone -- nothing scores on `duration_months`, so the
-- answer had nowhere to go.
--
-- `preferred_city` is set only where `work_mode = 'onsite'`. For 'remote' and
-- 'any' it is NULL, because a city is not an answer to a question that was not
-- asked.
--
-- THE DOMAINS ARE A FIXED LIST, not free text. They are matched against
-- `internship_offers.domain`, so they have to be spelled exactly as the offers
-- spell them. The six, after migration 022 closes the vocabulary:
--
--     Artificial Intelligence · Cloud Computing · Cybersecurity ·
--     Data Science · Software Engineering · Web Development
--
-- The answers vary deliberately. If everyone wanted the same thing the
-- preference term in the scoring would separate nobody.
--
-- Each student's FIRST domain is their own area of depth. A second domain is
-- listed only for the students who hold skills from a second area, and it is
-- that second area -- so their stated interest matches what they can actually
-- be scored against.
-- ============================================================================

USE internship_system;

TRUNCATE TABLE student_preference_profile;

INSERT INTO student_preference_profile
    (student_id, pay, work_mode, preferred_city, setting, domain_1, domain_2)
SELECT s.id, x.pay, x.work_mode, x.preferred_city, x.setting, x.domain_1, x.domain_2
FROM students s
JOIN users u ON u.id = s.user_id
JOIN (
    -- ---- AI track ----
    SELECT 'a.russo@seed.unime.it' AS em, 'required' AS pay, 'onsite' AS work_mode, 'Milano' AS preferred_city,
           'research' AS setting, 'Artificial Intelligence' AS domain_1, 'Cloud Computing' AS domain_2 UNION ALL
    SELECT 's.ferrari@seed.unime.it',      'preferred', 'any',    NULL,     'company',  'Artificial Intelligence', NULL UNION ALL
    SELECT 'b.conte@seed.unime.it',        'any',       'remote', NULL,     'company',  'Artificial Intelligence', 'Cybersecurity' UNION ALL
    SELECT 'j.park@seed.unime.it',         'preferred', 'onsite', 'Torino', 'research', 'Artificial Intelligence', NULL UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it', 'required',  'any',    NULL,     'any',      'Artificial Intelligence', NULL UNION ALL

    -- ---- DATA track ----
    SELECT 't.moretti@seed.unime.it',      'required',  'onsite', 'Milano', 'research', 'Data Science', NULL UNION ALL
    SELECT 'm.rizzo@seed.unime.it',        'preferred', 'any',    NULL,     'company',  'Data Science', NULL UNION ALL
    SELECT 'i.barbieri@seed.unime.it',     'any',       'remote', NULL,     'company',  'Data Science', NULL UNION ALL
    SELECT 'y.chen@seed.unime.it',         'preferred', 'onsite', 'Torino', 'research', 'Data Science', 'Artificial Intelligence' UNION ALL
    SELECT 'a.rahman@seed.unime.it',       'required',  'any',    NULL,     'any',      'Data Science', NULL UNION ALL

    -- ---- WEB track ----
    SELECT 'g.marino@seed.unime.it',       'required',  'onsite', 'Milano', 'any',      'Web Development', 'Software Engineering' UNION ALL
    SELECT 'e.ricci@seed.unime.it',        'preferred', 'any',    NULL,     'company',  'Web Development', 'Software Engineering' UNION ALL
    SELECT 'a.popescu@seed.unime.it',      'any',       'remote', NULL,     'company',  'Web Development', NULL UNION ALL
    SELECT 'g.palmieri@seed.unime.it',     'preferred', 'onsite', 'Torino', 'any',      'Web Development', NULL UNION ALL
    SELECT 'v.bruno@seed.unime.it',        'required',  'any',    NULL,     'any',      'Web Development', NULL UNION ALL

    -- ---- ENTERPRISE track ----
    SELECT 'r.villa@seed.unime.it',        'required',  'onsite', 'Milano', 'any',      'Software Engineering', 'Web Development' UNION ALL
    SELECT 'l.ferraro@seed.unime.it',      'preferred', 'any',    NULL,     'company',  'Software Engineering', 'Cloud Computing' UNION ALL
    SELECT 'd.esposito@seed.unime.it',     'any',       'remote', NULL,     'company',  'Software Engineering', NULL UNION ALL
    SELECT 'm.costa@seed.unime.it',        'preferred', 'onsite', 'Torino', 'any',      'Software Engineering', NULL UNION ALL
    SELECT 'c.serra@seed.unime.it',        'required',  'any',    NULL,     'any',      'Software Engineering', NULL UNION ALL

    -- ---- DEVOPS / CLOUD track ----
    SELECT 'c.romano@seed.unime.it',       'required',  'onsite', 'Milano', 'any',      'Cloud Computing', 'Web Development' UNION ALL
    SELECT 'o.haddad@seed.unime.it',       'preferred', 'any',    NULL,     'company',  'Cloud Computing', NULL UNION ALL
    SELECT 'p.colombo@seed.unime.it',      'any',       'remote', NULL,     'company',  'Cloud Computing', NULL UNION ALL
    SELECT 'd.fontana@seed.unime.it',      'preferred', 'onsite', 'Torino', 'any',      'Cloud Computing', 'Artificial Intelligence' UNION ALL
    SELECT 'a.vitale@seed.unime.it',       'required',  'any',    NULL,     'any',      'Cloud Computing', NULL UNION ALL

    -- ---- SECURITY track ----
    SELECT 'l.bianchi@seed.unime.it',      'required',  'onsite', 'Milano', 'any',      'Cybersecurity', NULL UNION ALL
    SELECT 'n.caruso@seed.unime.it',       'preferred', 'any',    NULL,     'company',  'Cybersecurity', 'Data Science' UNION ALL
    SELECT 'm.sanna@seed.unime.it',        'any',       'remote', NULL,     'company',  'Cybersecurity', NULL UNION ALL
    SELECT 's.gallo@seed.unime.it',        'preferred', 'onsite', 'Torino', 'any',      'Cybersecurity', NULL UNION ALL
    SELECT 'f.greco@seed.unime.it',        'required',  'any',    NULL,     'any',      'Cybersecurity', NULL
) x ON x.em = u.email;


-- ---------------------------------------------------------------------------
-- CHECK
-- ---------------------------------------------------------------------------

-- One row per student. 30, not fewer -- this JOINs on email, so a typo in an
-- address drops that student silently instead of failing.
SELECT COUNT(*) AS profiles FROM student_preference_profile;              -- 30

-- The spread the scoring needs. If any of these came back as one row, the
-- preference term would separate nobody.
SELECT pay,       COUNT(*) AS n FROM student_preference_profile GROUP BY pay;
SELECT work_mode, COUNT(*) AS n FROM student_preference_profile GROUP BY work_mode;
SELECT setting,   COUNT(*) AS n FROM student_preference_profile GROUP BY setting;
SELECT domain_1,  COUNT(*) AS n FROM student_preference_profile GROUP BY domain_1;

-- Every domain named here must exist on an offer, or that answer can never
-- match anything. Expect NO ROWS.
SELECT DISTINCT p.domain_1 AS orphan_domain
  FROM student_preference_profile p
 WHERE p.domain_1 IS NOT NULL
   AND p.domain_1 NOT IN (SELECT DISTINCT `domain` FROM internship_offers WHERE `domain` IS NOT NULL)
UNION
SELECT DISTINCT p.domain_2
  FROM student_preference_profile p
 WHERE p.domain_2 IS NOT NULL
   AND p.domain_2 NOT IN (SELECT DISTINCT `domain` FROM internship_offers WHERE `domain` IS NOT NULL);

-- A city must appear only where one was asked for. Expect NO ROWS.
SELECT student_id, work_mode, preferred_city
  FROM student_preference_profile
 WHERE (work_mode <> 'onsite' AND preferred_city IS NOT NULL)
    OR (work_mode =  'onsite' AND preferred_city IS NULL);