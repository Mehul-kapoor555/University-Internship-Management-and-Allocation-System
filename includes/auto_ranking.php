<?php
require_once __DIR__ . '/engine_runner.php';

/**
 * ============================================================================
 * AUTOMATIC APPLICATIONS AND RANKING DEFAULTS
 * ============================================================================
 * Fills in whatever a human did not do, so that nothing is ever missing when
 * the matcher runs. Split into two phases that fire at two different points of
 * the cycle:
 *
 *   applyStudentDefaults()       fires when APPLICATIONS CLOSE
 *       - students who applied to nothing get AUTO_APPLY_LIMIT applications
 *       - every student with applications gets a ranked preference list
 *
 *   applyOfferRankingDefaults()  fires when RANKING CLOSES
 *       - every offer with applicants gets them ALL ranked
 *
 * Why the two phases are split
 * ----------------------------
 * The order is not a convenience, it is a correctness requirement.
 *
 * Professors and companies rank the students who applied to their offer. So
 * every application has to EXIST before the ranking window opens. When both
 * phases ran together just before matching, the applications generated for
 * students who applied to nothing were created AFTER ranking had already
 * closed. Those students were invisible to the posters, who ranked only the
 * manual applicants. And because phase two skips any offer whose poster ranked
 * by hand, those late applicants were never added to that offer's ranking at
 * all - so the matcher had no opinion to use when they proposed, and they were
 * dropped for nothing.
 *
 * Generating the applications when applications close fixes that: by the time
 * the posters are asked to rank, every applicant is on their list.
 *
 * It also spreads the work. Each phase runs at the end of its own window
 * instead of all of it landing on the matching step, and the integrity checks
 * at each stage now have complete data to check.
 *
 * The rule
 * --------
 *   manual beats recommendation, always.
 *
 * For applications: one application a student made themselves is enough to
 * mean "this student chose for themselves". We then use only what they applied
 * to and add nothing - and anything the engine had added for them earlier is
 * removed, so their own choices are the whole list.
 *
 * For ranking: if a student saved their own ordering (source='manual') their
 * list is left completely untouched. Same for an offer whose poster ranked
 * applicants by hand.
 *
 * Students apply to a few offers; offers rank everyone
 * ----------------------------------------------------
 * A student who applied to nothing gets AUTO_APPLY_LIMIT applications, which
 * is how a real student behaves - they pick a few, not everything. An offer,
 * on the other hand, ranks EVERY applicant it has. If an offer left applicants
 * out, the matcher would have no opinion to use when those students proposed
 * to it, and they would be silently rejected.
 *
 * Ordering within a generated list
 * --------------------------------
 *   1. Entries the NLP engine scored, best rank first.
 *   2. Anything left over, in the order it was applied for.
 *
 * The second part matters. `recommendation_scores` only holds offers the
 * student is ELIGIBLE for, so an application to an offer the student does not
 * qualify for is scored nowhere. Without the fallback those applications would
 * vanish from the preference list. Application order is the honest tie-break:
 * it is what the student did.
 *
 * Everything below is scoped to one cycle. A cycle never sees another cycle's
 * applications, preferences or rankings.
 * ============================================================================
 */

/**
 * How many offers the engine applies to for a student who applied to nothing.
 * Kept here as one number so it can be changed in one place.
 */
if (!defined('AUTO_APPLY_LIMIT')) {
    define('AUTO_APPLY_LIMIT', 5);
}

/**
 * PHASE ONE — fires when applications close.
 *
 * Gives every active student applications, and every student with applications
 * a ranked preference list. Runs before the ranking window opens so posters
 * see every applicant they are supposed to rank.
 *
 * Safe to run repeatedly. Each run refreshes generated rows and leaves manual
 * rows alone.
 *
 * @return array Summary for display: what was generated, what was respected.
 */
function applyStudentDefaults(PDO $db, ?int $cycleId): array
{
    $summary = [
        'students_total'              => 0,
        'students_applied_themselves' => 0,
        'students_auto_applied'       => 0,
        'students_no_eligible_offers' => 0,
        'students_generated'          => 0,
        'students_manual'             => 0,
        'students_no_data'            => 0,
        'prefs_pruned'                => 0,
        'engine_failures'             => [],
    ];

    // Without a cycle there is nothing to scope anything to, and writing rows
    // with a NULL cycle is what caused the leak between cycles in the first
    // place. Say so instead of writing bad data.
    if ($cycleId === null) {
        $summary['engine_failures'][] = 'No active cycle — nothing was generated.';
        return $summary;
    }

    // ------------------------------------------------------------------
    // STEP 1 — students who applied to nothing get applications made for them
    // ------------------------------------------------------------------
    $allStudents = $db->query("
        SELECT s.id
        FROM students s
        JOIN users u ON u.id = s.user_id
        WHERE u.role = 'student' AND u.is_active = 1
    ")->fetchAll();

    $summary['students_total'] = count($allStudents);

    $countManualApps = $db->prepare("
        SELECT COUNT(*) FROM applications
        WHERE student_id = ? AND cycle_id = ?
          AND source = 'manual' AND status <> 'withdrawn'
    ");
    // "Has the engine already run for this student?"
    //
    // This asks the eligibility table, not recommendation_scores. The engine
    // writes one eligibility row per offer every time it runs, even for a
    // student who turns out to be eligible for nothing. recommendation_scores
    // only holds offers the student IS eligible for, so a student eligible for
    // nothing left no trace there and was scored again on every single run -
    // the students we gained nothing from were the ones we kept paying for.
    // Only the engine ever writes eligibility, so it is an honest marker.
    $engineHasRun = $db->prepare("SELECT COUNT(*) FROM eligibility WHERE student_id = ?");

    // Best-scored eligible offers first. `rank_position IS NULL` sorts 0 before
    // 1, so scored rows lead, and score breaks any remaining tie.
    $topOffers = $db->prepare("
        SELECT rs.offer_id
        FROM recommendation_scores rs
        JOIN internship_offers o ON o.id = rs.offer_id
        WHERE rs.student_id = ? AND o.status = 'open'
        ORDER BY (rs.rank_position IS NULL) ASC,
                 rs.rank_position ASC,
                 rs.score DESC
        LIMIT " . (int)AUTO_APPLY_LIMIT
    );

    $clearAutoApps = $db->prepare("
        DELETE FROM applications
        WHERE student_id = ? AND cycle_id = ? AND source = 'recommendation'
    ");
    $insertApp = $db->prepare("
        INSERT INTO applications (student_id, offer_id, cycle_id, source, status, cover_letter)
        VALUES (?, ?, ?, 'recommendation', 'pending',
                'Submitted from the recommendation ranking because no manual application was made for this cycle.')
    ");

    // Score everyone who needs it in ONE engine call.
    //
    // This used to sit inside the loop below, one call per student. Every call
    // started python and loaded MiniLM from scratch, which costs 15-20 seconds,
    // so 18 students took about five minutes and the page hit PHP's time limit.
    // The scoring itself takes milliseconds - it was the starting up that cost
    // everything. Now we work out who needs scoring, ask for all of them in one
    // go, and python loads the model a single time.
    $needScores = [];
    foreach ($allStudents as $row) {
        $studentId = (int)$row['id'];

        $countManualApps->execute([$studentId, $cycleId]);
        if ((int)$countManualApps->fetchColumn() > 0) {
            continue;                   // they chose for themselves, skipped below too
        }

        $engineHasRun->execute([$studentId]);
        if ((int)$engineHasRun->fetchColumn() === 0) {
            $needScores[] = $studentId;
        }
    }

    if (!empty($needScores)) {
        $res = EngineRunner::run('recommendation', ['student-ids' => implode(',', $needScores)]);
        if (!$res['success']) {
            $summary['engine_failures'][] = 'recommendation (batch): ' . $res['error'];
        } elseif (!empty($res['data']['failures'])) {
            // The batch keeps going past a bad student. Each one is named here
            // rather than quietly lost.
            foreach ($res['data']['failures'] as $failure) {
                $summary['engine_failures'][] = 'recommendation: ' . $failure;
            }
        }
    }

    foreach ($allStudents as $row) {
        $studentId = (int)$row['id'];

        $countManualApps->execute([$studentId, $cycleId]);
        if ((int)$countManualApps->fetchColumn() > 0) {
            // They chose for themselves. Remove anything the engine added for
            // them earlier, so only their own applications count — one manual
            // application means the system uses only those.
            $clearAutoApps->execute([$studentId, $cycleId]);
            $summary['students_applied_themselves']++;
            continue;
        }

        // Scores are already there: the batch call above generated them for
        // every student who was missing them.
        $topOffers->execute([$studentId]);
        $offerIds = array_map('intval', array_column($topOffers->fetchAll(), 'offer_id'));
        $offerIds = array_values(array_unique($offerIds));

        if (empty($offerIds)) {
            // This student is eligible for nothing that is open. Counted and
            // reported, never hidden.
            $summary['students_no_eligible_offers']++;
            continue;
        }

        $clearAutoApps->execute([$studentId, $cycleId]);
        foreach ($offerIds as $offerId) {
            $insertApp->execute([$studentId, $offerId, $cycleId]);
        }
        $summary['students_auto_applied']++;
    }

    // ------------------------------------------------------------------
    // STEP 2 — students -> student_preferences
    // ------------------------------------------------------------------
    $students = $db->prepare("
        SELECT DISTINCT a.student_id
        FROM applications a
        JOIN internship_offers o ON o.id = a.offer_id
        WHERE a.cycle_id = ?
          AND a.status <> 'withdrawn'
          AND o.status = 'open'
    ");
    $students->execute([$cycleId]);
    $students = $students->fetchAll();

    $hasManualPref = $db->prepare("
        SELECT COUNT(*) FROM student_preferences
        WHERE student_id = ? AND cycle_id = ? AND source = 'manual'
    ");

    // Recommendation order first, then anything unscored by application order.
    $orderedOffers = $db->prepare("
        SELECT a.offer_id
        FROM applications a
        JOIN internship_offers o ON o.id = a.offer_id
        LEFT JOIN recommendation_scores rs
               ON rs.student_id = a.student_id AND rs.offer_id = a.offer_id
        WHERE a.student_id = ?
          AND a.cycle_id = ?
          AND a.status <> 'withdrawn'
          AND o.status = 'open'
        ORDER BY (rs.rank_position IS NULL) ASC,
                 rs.rank_position ASC,
                 a.applied_at ASC,
                 a.id ASC
    ");

    $clearGenerated = $db->prepare("
        DELETE FROM student_preferences
        WHERE student_id = ? AND cycle_id = ? AND source <> 'manual'
    ");
    $insertPref = $db->prepare("
        INSERT INTO student_preferences (student_id, offer_id, `rank`, cycle_id, source)
        VALUES (?, ?, ?, ?, 'recommendation')
    ");

    foreach ($students as $s) {
        $studentId = (int)$s['student_id'];

        $hasManualPref->execute([$studentId, $cycleId]);
        if ((int)$hasManualPref->fetchColumn() > 0) {
            $summary['students_manual']++;
            continue;                       // the student chose; leave it alone
        }

        $orderedOffers->execute([$studentId, $cycleId]);
        $offerIds = array_map('intval', array_column($orderedOffers->fetchAll(), 'offer_id'));
        $offerIds = array_values(array_unique($offerIds));

        if (empty($offerIds)) {
            $summary['students_no_data']++;
            continue;
        }

        $clearGenerated->execute([$studentId, $cycleId]);
        $rank = 1;
        foreach ($offerIds as $offerId) {
            $insertPref->execute([$studentId, $offerId, $rank++, $cycleId]);
        }
        $summary['students_generated']++;
    }

    // ------------------------------------------------------------------
    // A13. Drop preferences for offers the student no longer qualifies for.
    //
    // A student who removed a required skill after applying keeps the
    // application - nothing here or anywhere else withdraws one - but the offer
    // has stopped being something they qualify for, so it must not go into the
    // matching as something they want.
    //
    // *** THIS IS THE ONE PLACE IN THIS FILE THAT TOUCHES A MANUAL ROW. ***
    //
    // Everywhere else `source = 'manual'` is left strictly alone, because the
    // student chose and the generator does not overrule a choice. The carve-out
    // is deliberate and as narrow as it can be: it deletes ONLY rows whose offer
    // the student is not eligible for, and leaves the order of everything else
    // exactly as they set it. A dead entry in a manual list is not a choice the
    // student made - it is a choice that stopped being available.
    //
    // It runs AFTER the rebuild loop above, not before, and that ordering is
    // load-bearing. The rebuild regenerates a list from `applications` without
    // consulting eligibility, so pruning first would simply see the lapsed offer
    // written straight back. Running last catches both kinds of list in one
    // pass: generated lists after they are rebuilt, manual lists which the loop
    // never touched.
    //
    // The verdict comes from `eligibility`, which the engine writes with the
    // real rule. No copy of that rule lives in this file.
    // ------------------------------------------------------------------
    $lapsed = $db->prepare("
        SELECT sp.student_id, sp.offer_id, o.title, st.user_id
        FROM student_preferences sp
        JOIN eligibility e
          ON e.student_id = sp.student_id AND e.offer_id = sp.offer_id
        JOIN internship_offers o ON o.id = sp.offer_id
        JOIN students st ON st.id = sp.student_id
        WHERE sp.cycle_id = ? AND e.is_eligible = 0
        ORDER BY sp.student_id ASC, o.title ASC
    ");
    $lapsed->execute([$cycleId]);
    $lapsedRows = $lapsed->fetchAll();

    if ($lapsedRows) {
        $dropPref = $db->prepare("
            DELETE FROM student_preferences
            WHERE student_id = ? AND offer_id = ? AND cycle_id = ?
        ");
        foreach ($lapsedRows as $row) {
            $dropPref->execute([(int)$row['student_id'], (int)$row['offer_id'], $cycleId]);
            $summary['prefs_pruned']++;

            // A13 again: the student is told it lapsed, and told plainly that
            // the application itself still stands.
            notify(
                $db,
                (int)$row['user_id'],
                'An application lapsed',
                'You no longer meet the requirements for "' . $row['title'] . '", so it has '
                    . 'been left out of this cycle\'s matching. The application itself has '
                    . 'NOT been withdrawn and stays on your record.',
                'warning',
                '/applications.php'
            );
        }
    }

    return $summary;
}

/**
 * PHASE TWO — fires when the ranking window closes.
 *
 * Gives every offer with applicants a complete ranking of them. Runs after the
 * posters have had their turn, so a poster who ranked by hand is never
 * overwritten, and an offer nobody ranked still arrives at the matcher with a
 * full opinion.
 *
 * Safe to run repeatedly.
 *
 * @return array Summary for display: what was generated, what was respected.
 */
function applyOfferRankingDefaults(PDO $db, ?int $cycleId): array
{
    $summary = [
        'offers_total'     => 0,
        'offers_generated' => 0,
        'offers_manual'    => 0,
        'offers_no_data'   => 0,
        'ranks_pruned'      => 0,
        'engine_failures'  => [],
    ];

    if ($cycleId === null) {
        $summary['engine_failures'][] = 'No active cycle — nothing was generated.';
        return $summary;
    }

    // ------------------------------------------------------------------
    // Offers -> offer_rankings (every applicant, not a top few)
    // ------------------------------------------------------------------
    $offers = $db->prepare("
        SELECT DISTINCT o.id
        FROM internship_offers o
        JOIN applications a
          ON a.offer_id = o.id AND a.status <> 'withdrawn' AND a.cycle_id = ?
        WHERE o.status = 'open'
    ");
    $offers->execute([$cycleId]);
    $offers = $offers->fetchAll();

    $summary['offers_total'] = count($offers);

    $hasManualRank = $db->prepare("
        SELECT COUNT(*) FROM offer_rankings
        WHERE offer_id = ? AND cycle_id = ? AND source = 'manual'
    ");
    $countApplicantRanks = $db->prepare("SELECT COUNT(*) FROM applicant_rankings WHERE offer_id = ?");

    // C7. A rejected applicant is never put into a generated ranking.
    //
    // This is the case where the poster has pressed Accept/Reject but has NOT
    // ranked anybody by hand. There is still no ordering, so one is generated -
    // but only over the applicants the poster kept. The order comes from the
    // recommendation scores in `applicant_rankings`, exactly as before.
    //
    // 'accepted' and 'pending' both stay. Accept is a no-op by design: every
    // applicant is already in the list, so accepting changes nothing and is left
    // exactly as it was. Only Reject carries meaning.
    $orderedApplicants = $db->prepare("
        SELECT a.student_id
        FROM applications a
        LEFT JOIN applicant_rankings ar
               ON ar.offer_id = a.offer_id AND ar.student_id = a.student_id
        WHERE a.offer_id = ?
          AND a.cycle_id = ?
          AND a.status <> 'withdrawn'
          AND a.status <> 'rejected'
        ORDER BY (ar.rank_position IS NULL) ASC,
                 ar.rank_position ASC,
                 a.applied_at ASC,
                 a.id ASC
    ");

    $clearGeneratedRanks = $db->prepare("
        DELETE FROM offer_rankings
        WHERE offer_id = ? AND cycle_id = ? AND source <> 'manual'
    ");
    $insertRank = $db->prepare("
        INSERT INTO offer_rankings (offer_id, student_id, `rank`, cycle_id, source)
        VALUES (?, ?, ?, ?, 'recommendation')
    ");

    // Rank every offer that needs it in ONE engine call, for the same reason
    // as phase one: python and MiniLM start up once instead of once per offer.
    // Offers whose poster ranked by hand are left out of the batch entirely -
    // we are not going to pay to score something we will not use.
    $needRanking = [];
    foreach ($offers as $o) {
        $offerId = (int)$o['id'];

        $hasManualRank->execute([$offerId, $cycleId]);
        if ((int)$hasManualRank->fetchColumn() > 0) {
            continue;                       // the poster chose; skipped below too
        }

        $countApplicantRanks->execute([$offerId]);
        if ((int)$countApplicantRanks->fetchColumn() === 0) {
            $needRanking[] = $offerId;
        }
    }

    if (!empty($needRanking)) {
        $res = EngineRunner::run('applicant_ranking', ['offer-ids' => implode(',', $needRanking)]);
        if (!$res['success']) {
            $summary['engine_failures'][] = 'applicant_ranking (batch): ' . $res['error'];
        } elseif (!empty($res['data']['failures'])) {
            foreach ($res['data']['failures'] as $failure) {
                $summary['engine_failures'][] = 'applicant_ranking: ' . $failure;
            }
        }
    }

    foreach ($offers as $o) {
        $offerId = (int)$o['id'];

        $hasManualRank->execute([$offerId, $cycleId]);
        if ((int)$hasManualRank->fetchColumn() > 0) {
            $summary['offers_manual']++;
            continue;                       // the poster chose; leave it alone
        }

        // Applicant scores are already there from the batch call above.
        // Applicants added after that are still ranked - they fall in by
        // application order below.
        $orderedApplicants->execute([$offerId, $cycleId]);
        $studentIds = array_map('intval', array_column($orderedApplicants->fetchAll(), 'student_id'));
        $studentIds = array_values(array_unique($studentIds));

        if (empty($studentIds)) {
            $summary['offers_no_data']++;
            continue;
        }

        $clearGeneratedRanks->execute([$offerId, $cycleId]);
        $rank = 1;
        foreach ($studentIds as $studentId) {
            $insertRank->execute([$offerId, $studentId, $rank++, $cycleId]);
        }
        $summary['offers_generated']++;
    }

    // ------------------------------------------------------------------
    // C7. Take rejected applicants out of rankings that already exist.
    //
    // This is the half that the filter above cannot reach, and it is the case
    // that actually bit: the poster opened their applicants page (which
    // auto-ranks on open), THEN pressed Reject. The ranking was already written
    // by then, so the rejected student is still sitting in it - and the matcher
    // reads `offer_rankings`, not `applications.status`.
    //
    // The result was an offer with capacity 2 handing both seats to students the
    // professor had rejected, while the one student they kept got nothing. No
    // error, nothing in any log.
    //
    // *** THIS TOUCHES MANUAL ROWS TOO, and that is deliberate. ***
    //
    // A poster who ranked by hand and then rejected someone has said two things,
    // and the rejection is the later and more specific of the two. Leaving a
    // rejected student in a hand-made list would mean the matcher could still
    // give them the seat, which is the exact bug. Everything else about the
    // manual order is left alone - only the rejected rows go.
    //
    // Nothing needs to change in either engine. `matching_engine.py` and
    // `stability_verifier.py` both read `offer_rankings`, so removing a row here
    // is seen identically by both, and the matcher already skips a student it
    // has not ranked (matching_engine.py:55) rather than failing on them.
    // ------------------------------------------------------------------
    $rejectedRanks = $db->prepare("
        SELECT o_rank.offer_id, o_rank.student_id
        FROM offer_rankings o_rank
        JOIN applications a
          ON a.offer_id = o_rank.offer_id
         AND a.student_id = o_rank.student_id
         AND a.cycle_id = o_rank.cycle_id
        WHERE o_rank.cycle_id = ?
          AND a.status = 'rejected'
    ");
    $rejectedRanks->execute([$cycleId]);
    $toDrop = $rejectedRanks->fetchAll();

    if ($toDrop) {
        $dropRank = $db->prepare("
            DELETE FROM offer_rankings
            WHERE offer_id = ? AND student_id = ? AND cycle_id = ?
        ");
        foreach ($toDrop as $row) {
            $dropRank->execute([(int)$row['offer_id'], (int)$row['student_id'], $cycleId]);
            $summary['ranks_pruned']++;
        }

        // The ranks left behind are now 1,3,4... where one was removed. That is
        // harmless: the matcher reads them as an ORDER BY, never as positions,
        // so a gap changes nothing about who outranks whom. Renumbering them
        // would mean rewriting rows the poster set by hand for no gain.
    }

    return $summary;
}

/** One-line human summary of what applyStudentDefaults() did. */
function describeStudentDefaults(array $s): string
{
    $parts = [];
    $parts[] = $s['students_total'] . ' student(s) checked';
    if ($s['students_applied_themselves']) $parts[] = $s['students_applied_themselves'] . ' applied themselves';
    if ($s['students_auto_applied'])       $parts[] = $s['students_auto_applied'] . ' had ' . AUTO_APPLY_LIMIT . ' application(s) generated';
    $parts[] = $s['students_generated'] . ' preference list(s) generated';
    if ($s['students_manual'])             $parts[] = $s['students_manual'] . ' kept as manually ranked';
    if ($s['prefs_pruned'])                $parts[] = $s['prefs_pruned'] . ' lapsed preference(s) dropped';

    $text = implode(', ', $parts) . '.';

    // Anyone the engine could not place is named here rather than quietly
    // left out of the matching.
    if ($s['students_no_eligible_offers']) {
        $text .= ' ' . $s['students_no_eligible_offers']
              . ' student(s) are eligible for no open offer and will not be matched.';
    }
    if ($s['students_no_data']) {
        $text .= ' ' . $s['students_no_data']
              . ' student(s) had applications but no open offer left to rank.';
    }
    if (!empty($s['engine_failures'])) {
        $text .= ' ' . count($s['engine_failures']) . ' engine call(s) failed.';
    }

    return $text;
}

/** One-line human summary of what applyOfferRankingDefaults() did. */
function describeOfferRankingDefaults(array $s): string
{
    $parts = [];
    $parts[] = $s['offers_total'] . ' offer(s) with applicants checked';
    $parts[] = $s['offers_generated'] . ' ranking(s) generated';
    if ($s['offers_manual'])  $parts[] = $s['offers_manual'] . ' kept as manually ranked';
    if ($s['offers_no_data']) $parts[] = $s['offers_no_data'] . ' had no applicants left to rank';
    if ($s['ranks_pruned'])   $parts[] = $s['ranks_pruned'] . ' rejected applicant(s) removed from rankings';

    $text = implode(', ', $parts) . '.';

    if (!empty($s['engine_failures'])) {
        $text .= ' ' . count($s['engine_failures']) . ' engine call(s) failed.';
    }

    return $text;
}