<?php
/**
 * ============================================================================
 * INTERNSHIP LIFECYCLE STATE MACHINE — DEFINITION (Layer 1)
 * ============================================================================
 * Pure data description of one accepted placement's lifecycle. This file does
 * NOT execute; it describes the workflow. LifecycleStateMachine reads it and
 * drives transitions. Read top-to-bottom, this IS the state diagram.
 *
 * This is the architectural twin of cycle_state_machine.php: same declarative
 * shape, a different lifecycle. The cycle machine governs a whole semester and
 * runs once; this machine governs one placement and runs once per accepted
 * placement, so many instances progress concurrently.
 *
 * ---------------------------------------------------------------------------
 * THE APPROVAL CHAIN
 * ---------------------------------------------------------------------------
 * The agreement is approved by four people, in order:
 *
 *      student  ->  supervisor  ->  academic tutor  ->  coordinator
 *
 * Each approval is given by drawing a signature, and each one re-renders the
 * agreement with every signature gathered so far on it. Everything here is
 * called "approval", never "signature": a signature IS an approval, and one
 * word for one idea keeps this file readable.
 *
 * SUPERVISOR vs ACADEMIC TUTOR. The supervisor is whoever posted the offer —
 * a professor for a research placement, a company for a company placement. The
 * academic tutor is the university professor who oversees the student. They
 * are different people; a professor is excluded from tutoring a student on
 * their own offer.
 *
 * REJECTION ALWAYS RETURNS TO THE STUDENT. Any of the three approvers can send
 * the placement back, and it always goes to the student — never to the
 * previous approver. The student certified the details, so every correction is
 * theirs. On entry to 'revising' every signature is VOIDED, because a
 * signature must never sit on a document that changed after it was given. The
 * chain then restarts from the supervisor.
 *
 * ---------------------------------------------------------------------------
 * THREE KEYS BEYOND THE CYCLE DEFINITION'S VOCABULARY
 * ---------------------------------------------------------------------------
 *   'on_entry'      side effects fired when a state is ENTERED (generate a
 *                   document, void signatures, send email).
 *   'awaits_form'   the Google form kind this state waits on (drives webhook
 *                   routing). Only 'final_docs' uses it now, and it waits on a
 *                   SET of three (the join).
 *   'trigger'       who may fire this transition, which is what decides the
 *                   page its button appears on:
 *                     student     the student's placement page
 *                     supervisor  professor/hosted.php and company/hosted.php
 *                     professor   professor/supervised.php (the academic tutor)
 *                     coordinator admin/lifecycle-dashboard.php
 *                     webhook     no button; form-receiver.php fires it
 *
 * ---------------------------------------------------------------------------
 * SIGNATURES IN, DOCUMENTS OUT
 * ---------------------------------------------------------------------------
 * Approvals happen inside the app, because a signature needs to know exactly
 * who gave it. The three closing documents arrive by Google Form, because they
 * are data collection and one of the three submitters may have no account.
 * ============================================================================
 */

return [

    'allocated' => [
        'label' => 'Allocated',
        'description' => 'The placement has been accepted. The student has not started the paperwork yet.',
        'visible_to' => ['coordinator', 'student', 'professor'],
        'is_terminal' => false,
        'transitions' => [
            'begin_documentation' => [
                'target' => 'doc_pending',
                'label' => 'Start my paperwork',
                'requires' => [],
                // The student starts their own paperwork, as they do in the
                // real tirocinio by submitting the progetto formativo. They
                // also sign first, because they are the one certifying that
                // the details in the agreement are correct.
                //
                // The coordinator still holds a gate, but at cycle level:
                // academic_cycles.documentation_open. Until that is set the
                // student page shows no button, because documentation must not
                // begin before the placement has an academic tutor.
                'trigger' => 'student',
            ],
        ],
    ],

    'doc_pending' => [
        'label' => 'Awaiting student approval',
        'description' => 'The agreement has been generated. The student reads it, checks the details are correct, and approves it by signing.',
        'visible_to' => ['coordinator', 'student'],
        'is_terminal' => false,
        'on_entry' => ['generate_agreement', 'email_student_agreement'],
        'transitions' => [
            'student_approve' => [
                'target' => 'awaiting_supervisor_approval',
                'label' => 'Sign and send to the supervisor',
                'requires' => [],
                'trigger' => 'student',
            ],
        ],
    ],

    'awaiting_supervisor_approval' => [
        'label' => 'Awaiting supervisor approval',
        'description' => 'The professor or company that posted the offer approves the agreement by signing it.',
        'visible_to' => ['coordinator', 'professor', 'company', 'student'],
        'is_terminal' => false,
        'on_entry' => ['generate_agreement', 'email_supervisor_approve'],
        'transitions' => [
            'supervisor_approve' => [
                'target' => 'awaiting_tutor_approval',
                'label' => 'Sign and send',
                'requires' => [],
                'trigger' => 'supervisor',
            ],
            'supervisor_reject' => [
                'target' => 'revising',
                'label' => 'Send back to the student',
                'requires' => [],
                'trigger' => 'supervisor',
            ],
        ],
    ],

    'awaiting_tutor_approval' => [
        'label' => 'Awaiting academic tutor approval',
        'description' => 'The academic tutor approves the agreement by signing it.',
        'visible_to' => ['coordinator', 'professor', 'student'],
        'is_terminal' => false,
        'on_entry' => ['generate_agreement', 'email_tutor_approve'],
        'transitions' => [
            'tutor_approve' => [
                'target' => 'awaiting_coord_approval',
                'label' => 'Sign and send',
                'requires' => [],
                'trigger' => 'professor',
            ],
            'tutor_reject' => [
                'target' => 'revising',
                'label' => 'Send back to the student',
                'requires' => [],
                'trigger' => 'professor',
            ],
        ],
    ],

    'awaiting_coord_approval' => [
        'label' => 'Awaiting coordinator approval',
        'description' => 'The coordinator gives the last approval on the agreement. The internship starts once it is signed.',
        'visible_to' => ['coordinator', 'student'],
        'is_terminal' => false,
        'on_entry' => ['generate_agreement', 'email_coordinator_approve'],
        'transitions' => [
            'coord_approve' => [
                'target' => 'active',
                'label' => 'Sign and start the internship',
                'requires' => [],
                'trigger' => 'coordinator',
            ],
            'coord_reject' => [
                'target' => 'revising',
                'label' => 'Send back to the student',
                'requires' => [],
                'trigger' => 'coordinator',
            ],
        ],
    ],

    'active' => [
        'label' => 'Active',
        'description' => 'The agreement is fully signed and the internship is running. It stays here until the student begins closure.',
        'visible_to' => ['coordinator', 'student', 'professor', 'company'],
        'is_terminal' => false,
        'on_entry' => ['generate_agreement', 'email_all_activated'],
        'transitions' => [
            // The student begins closure, not the coordinator.
            //
            // Closure starts with the student's final report, so the person
            // who writes it is the person who starts the process — the same
            // reasoning that put the first signature on the agreement in the
            // student's hands. A coordinator cannot know the report is ready.
            'begin_closure' => [
                'target' => 'final_docs',
                'label' => 'Begin closure',
                'requires' => [],
                'trigger' => 'student',
            ],
        ],
    ],

    'final_docs' => [
        'label' => 'Final documents',
        'description' => 'Waiting on three independent submissions: the student final report, the supervisor evaluation, and the academic tutor assessment. Only the submission that completes the set advances the placement.',
        'visible_to' => ['coordinator', 'student', 'professor', 'company'],
        'is_terminal' => false,
        'on_entry' => ['email_final_form_links'],
        'awaits_form' => ['final_report', 'company_evaluation', 'professor_assessment'], // JOIN
        'transitions' => [
            'submit_final' => [
                'target' => 'awaiting_final_approval',
                'label' => 'All final documents received',
                'requires' => [],           // fired only when the join is complete
                'trigger' => 'webhook',
            ],
        ],
    ],

    'awaiting_final_approval' => [
        'label' => 'Awaiting final approval',
        'description' => 'All three closing documents are in. The coordinator has the final say on whether the internship is complete.',
        'visible_to' => ['coordinator', 'professor', 'student'],
        'is_terminal' => false,
        'on_entry' => ['email_coordinator_final_approve'],
        'transitions' => [
            'final_approve' => [
                'target' => 'closed',
                'label' => 'Approve and close the internship',
                'requires' => [],
                'trigger' => 'coordinator',
            ],
            'final_reject' => [
                // Back to collecting the documents only — NOT to 'revising'.
                // The agreement was fully signed months ago and nothing about
                // it is in question; it is the closing paperwork that is wrong.
                // Sending it to 'revising' would make four people re-sign a
                // document that was never disputed.
                //
                // What exactly is wrong is discussed by email. This portal
                // records decisions; it does not host the conversation.
                'target' => 'final_docs',
                'label' => 'Send the documents back',
                'requires' => [],
                'trigger' => 'coordinator',
            ],
        ],
    ],

    'revising' => [
        'label' => 'Revising',
        'description' => 'An approver sent the agreement back. Every signature has been voided and the student must correct the details and sign again. The chain then restarts from the supervisor.',
        'visible_to' => ['coordinator', 'student'],
        'is_terminal' => false,
        // Order matters: void first, then re-render so the agreement comes back
        // with every signature line empty again.
        'on_entry' => ['void_signatures', 'generate_agreement',
                       'generate_revision_notice', 'email_student_revision',
                       'notify_student_revision'],
        'transitions' => [
            'student_resubmit' => [
                'target' => 'awaiting_supervisor_approval',
                'label' => 'Sign and send to the supervisor',
                'requires' => [],
                'trigger' => 'student',
            ],
            'abandon' => [
                'target' => 'rejected',
                'label' => 'Abandon placement',
                'requires' => [],
                'trigger' => 'coordinator',
            ],
        ],
    ],

    'rejected' => [
        'label' => 'Rejected',
        'description' => 'The placement was abandoned. A rejection notice was generated and the parties notified. Terminal.',
        'visible_to' => ['coordinator', 'student', 'professor', 'company'],
        'is_terminal' => true,
        'on_entry' => ['generate_rejection_notice', 'email_rejection',
                       'notify_student_rejected'],
        'transitions' => [],
    ],

    'closed' => [
        'label' => 'Closed',
        'description' => 'The internship is complete. A completion certificate was generated and all parties notified. Terminal.',
        'visible_to' => ['coordinator', 'student', 'professor', 'company'],
        'is_terminal' => true,
        'on_entry' => ['generate_certificate', 'email_certificate'],
        'transitions' => [],
    ],

];
