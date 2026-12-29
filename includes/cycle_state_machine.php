<?php
/**
 * ============================================================================
 * CYCLE STATE MACHINE — DEFINITION (Layer 1)
 * ============================================================================
 * Pure data description of the cycle lifecycle. This file does NOT execute;
 * it just describes the workflow. The engine reads it and drives transitions.
 * Read top-to-bottom, this IS the state diagram.
 * ============================================================================
 */

return [

    'DRAFT' => [
        'label' => 'Draft',
        'description' => 'Coordinator is setting up the cycle. Nothing is open to other roles yet.',
        'visible_to' => ['coordinator'],
        'is_terminal' => false,
        'transitions' => [
            'open_applications' => [
                'target' => 'APPLICATIONS_OPEN',
                'label' => 'Open applications',
                'requires' => ['check_cycle_has_offers'],
                'on_transition' => 'action_notify_all_applications_open',
            ],
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
        ],
    ],

    'APPLICATIONS_OPEN' => [
        'label' => 'Applications open',
        'description' => 'Students may apply to offers and rank their preferences. Deadline is enforced by the coordinator, not automatically.',
        'visible_to' => ['student', 'company', 'professor', 'coordinator'],
        'is_terminal' => false,
        'transitions' => [
            'close_applications' => [
                'target' => 'APPLICATIONS_INTEGRITY',
                'label' => 'Close applications',
                'requires' => [],
                // Closing applications is also where the recommendation engine
                // fills in for students who did not apply or did not rank. It
                // has to happen here, before the ranking window opens, so the
                // posters see every applicant they are meant to rank.
                'on_transition' => 'action_close_applications',
            ],
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
        ],
    ],

    'APPLICATIONS_INTEGRITY' => [
        'label' => 'Reviewing applications',
        'description' => 'Coordinator verifies applications and preferences are clean and complete before opening ranking.',
        'visible_to' => ['coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'open_ranking' => [
                'target' => 'RANKING_OPEN',
                'label' => 'Approve and open ranking',
                'requires' => [
                    'check_applications_present',
                    'check_all_applications_valid',
                    'check_all_students_have_preferences',
                    'check_no_orphaned_applications',
                ],
                'on_transition' => 'action_notify_posters_to_rank',
            ],
            'reopen_applications' => [
                'target' => 'APPLICATIONS_OPEN',
                'label' => 'Reopen applications (fix issues)',
                'requires' => [],
            ],
        ],
    ],

    'RANKING_OPEN' => [
        'label' => 'Ranking open',
        'description' => 'Professors and companies rank the students who applied to their offers. Students can still see status but cannot change applications.',
        'visible_to' => ['company', 'professor', 'coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'close_ranking' => [
                'target' => 'RANKING_INTEGRITY',
                'label' => 'Close ranking',
                'requires' => [],
                // Closing ranking is also where any offer the poster did not
                // rank gets a full ranking from the NLP scores, so every offer
                // reaches the matcher with an opinion on all its applicants.
                'on_transition' => 'action_close_ranking',
            ],
        ],
    ],

    'RANKING_INTEGRITY' => [
        'label' => 'Reviewing rankings',
        'description' => 'Coordinator verifies every offer with applicants has a complete ranking before running the matching engine.',
        'visible_to' => ['coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'run_matching' => [
                'target' => 'MATCHING_RUNNING',
                'label' => 'Approve rankings and open matching',
                'requires' => [
                    'check_all_offers_ranked',
                    'check_rankings_reference_applicants_only',
                ],
                // No action here on purpose.
                //
                // This used to carry 'action_run_matching_engine', which started
                // the matcher in the middle of this transition's transaction.
                // That transaction holds a write lock on the cycle's row, and
                // matching_rounds has a foreign key to that row, so the engine's
                // INSERT waited for a lock PHP would not release until the engine
                // returned. Each waited for the other until MySQL timed the
                // engine out, and the cycle landed in MATCHING_RUNNING with no
                // round and no error shown.
                //
                // Matching is now started by the coordinator from a button once
                // the cycle is already in this state, so no transaction is open
                // while it runs. See admin/cycle-control.php.
            ],
            'reopen_ranking' => [
                'target' => 'RANKING_OPEN',
                'label' => 'Reopen ranking (fix issues)',
                'requires' => [],
            ],
        ],
    ],

    'MATCHING_RUNNING' => [
        'label' => 'Matching in progress',
        'description' => 'The Gale-Shapley engine and stability verifier are executing. Transient state; coordinator advances after review.',
        'visible_to' => ['coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'matching_complete' => [
                'target' => 'MATCHING_INTEGRITY',
                'label' => 'Matching complete — review results',
                'requires' => ['check_matching_round_exists', 'check_verifier_confirms_stability'],
            ],
        ],
    ],

    'MATCHING_INTEGRITY' => [
        'label' => 'Reviewing matching results',
        'description' => 'Coordinator reviews the tentative allocations and the stability verifier report before publishing to students.',
        'visible_to' => ['coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'publish_to_students' => [
                'target' => 'RESULTS_PUBLISHED',
                'label' => 'Publish results to students',
                'requires' => ['check_matching_stable'],
                'on_transition' => 'action_publish_results_to_students',
            ],
            'discard_and_rerun' => [
                'target' => 'RANKING_INTEGRITY',
                'label' => 'Discard results and return to ranking review',
                'requires' => [],
                'on_transition' => 'action_discard_current_round',
            ],
        ],
    ],

    'RESULTS_PUBLISHED' => [
        'label' => 'Results published — awaiting student decisions',
        'description' => 'Matched students can accept or reject their offer. No response by the deadline is treated as automatic rejection. Professors and companies still do NOT see the results at this stage.',
        'visible_to' => ['student', 'coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'close_decisions' => [
                // Closing decisions now opens the swap window rather than going
                // straight to the review.
                //
                // Everything the swap market needs is settled at exactly this
                // moment and not a moment earlier: every placement has an
                // answer, so the pool of tradeable seats is finally known. A
                // pending placement might still have become a rejection, and a
                // rejected seat belongs to nobody, so planning rotations before
                // this point would plan them around students who then vanish.
                'target' => 'SWAP_WINDOW',
                'label' => 'Close decision window',
                'requires' => [],
                // Unchanged: this is still what settles anyone who did not
                // answer, and it is what hands the swap window a clean pool.
                'on_transition' => 'action_timeout_pending_decisions',
            ],
        ],
    ],

    /*
     * THE SWAP WINDOW
     *
     * The matching is stable and the verifier proved it: no single student and
     * single offer would both rather have each other. That is not the same as
     * nobody being able to do better. Two or three students can all move up
     * their own preference lists at once by rotating seats between them, and no
     * one of them could have reached that alone -- which is precisely why
     * Gale-Shapley cannot find it and why this is a phase of its own rather
     * than a change to the matcher.
     *
     * The window is a period of work by other people, like the application and
     * ranking windows before it, and it is followed by the same review step it
     * always was. Nothing about the states around it changed.
     *
     * Students are in visible_to because they answer a swap offer on their own
     * placement page.
     */
    'SWAP_WINDOW' => [
        'label' => 'Swap window open',
        'description' => 'Every placement has an answer, so students holding a placement they ranked low can be offered a rotation with each other. The coordinator plans, reviews and offers the rotations; the students in each one all have to agree before anybody moves.',
        'visible_to' => ['student', 'coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'close_swaps' => [
                'target' => 'POST_DECISION_INTEGRITY',
                'label' => 'Close the swap window',
                // No action on purpose. Rotations are executed one at a time
                // from admin/swaps.php, as and when their members all agree, so
                // by the time the window closes there is nothing left to do.
                // The check refuses to close over a rotation that students are
                // still answering, and warns rather than fails so the
                // coordinator can close anyway and say why.
                'requires' => ['check_no_open_swap_offers'],
            ],
        ],
    ],

    'POST_DECISION_INTEGRITY' => [
        'label' => 'Reviewing decisions',
        'description' => 'Coordinator reviews who accepted, who rejected, and who timed out. Decides whether to run another matching round for unmatched students, or to finalise the cycle.',
        'visible_to' => ['coordinator'],
        'is_terminal' => false,
        'transitions' => [
            // A cycle can be abandoned from any step, not only at the start.
            // Getting stuck part way through with no way out meant the only
            // escape was editing the database by hand.
            'cancel' => [
                'target' => 'CANCELLED',
                'label' => 'Cancel cycle',
                'requires' => [],
                // Stands the cycle down as well as marking it cancelled: a
                // cancelled cycle is not the one the system should be running.
                'on_transition' => 'action_deactivate_cycle',
            ],
            'run_next_round' => [
                'target' => 'MATCHING_RUNNING',
                'label' => 'Run next matching round for remaining students',
                'requires' => [
                    'check_unmatched_pool_nonempty',
                    'check_unclaimed_offers_exist',
                ],
                // No action, for the same reason as run_matching above: the
                // engine cannot run inside this transition's transaction. This
                // lands in MATCHING_RUNNING, where the coordinator runs the
                // engine and the verifier from the buttons, exactly as in
                // round one.
                'increments_round' => true,
            ],
            'finalise' => [
                'target' => 'FINAL_PUBLICATION',
                'label' => 'Finalise cycle and publish to companies/professors',
                'requires' => [],
                'on_transition' => 'action_publish_to_posters',
            ],
        ],
    ],

    'FINAL_PUBLICATION' => [
        'label' => 'Cycle closed — final results shared',
        'description' => 'Terminal state. All accepted matches are now visible to professors and companies. No further transitions.',
        'visible_to' => ['student', 'company', 'professor', 'coordinator'],
        'is_terminal' => true,
        'transitions' => [],
    ],

    'CANCELLED' => [
        'label' => 'Cycle cancelled',
        'description' => 'Terminal state. The coordinator killed this cycle. No further activity.',
        'visible_to' => ['coordinator'],
        'is_terminal' => true,
        'transitions' => [],
    ],

];