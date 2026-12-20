<?php
/**
 * ============================================================================
 * ASSESSMENT FORM DEFINITIONS
 * ============================================================================
 * The questions asked at the end of an internship, as data.
 *
 * One definition, three consumers:
 *   simulate-form.php          renders the fallback web form from it
 *   PdfGenerator               renders the completed answers from it
 *   tools/google-forms-setup.gs  BUILDS the Google Forms from it
 *
 * The last one is the important one. The Apps Script carries a copy of this
 * same list, creates the Google Forms from it, and sends answers back keyed by
 * the ids below — so a Google Form and this project's own form produce an
 * identical answers object, and nothing downstream can tell them apart.
 *
 * KEEPING THE TWO COPIES IN STEP
 * If you change a question here, change it in tools/google-forms-setup.gs and
 * re-run the generator. The ids are the contract; the wording is not.
 *
 * The supervisor form mirrors UniME's "Scheda di valutazione finale del
 * tirocinio" — same sections, same four-point scale, same seven capability
 * rows. English only: Google Forms has no second-language column, and a title
 * carrying both languages reads badly in a form someone fills on a phone.
 *
 * NO SIGNATURE FIELD. Google Forms cannot capture one, and a typed name
 * pretending to be a signature is worse than no signature at all. What a
 * submission actually proves is possession of the link — which is why the
 * token is unguessable. The respondent's name is asked as a plain question so
 * the record says who filled it in.
 *
 * QUESTION TYPES
 *   text      one line
 *   textarea  free text, several lines
 *   scale     the scheda's 4 / 3 / 2 / 1 / x
 *   grid      several rows, each answered on that same scale
 *   choice    a short list of options
 *
 * THE SCALE, as printed on the original:
 *   4 = excellent   3 = good   2 = average   1 = poor   x = not applicable
 * ============================================================================
 */

return [

    'company_evaluation' => [
        'title' => 'Internship assessment form',
        'for'   => 'Host institution supervisor',
        'intro' => 'Completed by whoever supervised the intern at the host institution. '
                 . 'This form covers one placement and takes about five minutes.',
        'questions' => [
            [
                'id'    => 'respondent',
                'type'  => 'text',
                'label' => 'Your name and role at the host institution',
                'required' => true,
            ],
            [
                'id'    => 'student',
                'type'  => 'text',
                'label' => 'Name of the student you are assessing',
                'required' => true,
            ],
            [
                'id'    => 'placement',
                'type'  => 'text',
                'label' => 'Name of the internship / placement',
                'required' => true,
            ],
            [
                'id'    => 'aims',
                'type'  => 'textarea',
                'label' => 'What were the aims and goals of this internship?',
                'required' => true,
            ],
            [
                'id'    => 'fulfilled',
                'type'  => 'scale',
                'label' => 'Have those aims and goals been fulfilled?',
                'required' => true,
            ],
            [
                'id'    => 'capability',
                'type'  => 'grid',
                'label' => 'Student capability assessment',
                'help'  => 'Rate each of the following.',
                'required' => true,
                'rows'  => [
                    'adaptation' => 'Adaptation to the working environment',
                    'colleagues' => 'Colleagues and co-workers interactions',
                    'teamwork'   => 'Team working',
                    'motivation' => 'Interests and motivations',
                    'understand' => 'Task understanding',
                    'autonomy'   => 'Task implementation independence',
                    'planning'   => 'Task planning and management',
                ],
            ],
            [
                'id'    => 'overall',
                'type'  => 'scale',
                'label' => 'Is the internship satisfactory overall?',
                'required' => true,
            ],

            // --- Beyond the original scheda ---------------------------------
            // Three additions. The first two tell the internship office
            // something the paper form never captured: whether this host is
            // worth going back to, and whether the student arrived ready for
            // the work. The third is a channel for anything that does not fit
            // a scale, which on a paper form ends up written in the margin.
            [
                'id'    => 'host_again',
                'type'  => 'choice',
                'label' => 'Would you host another intern from the same programme?',
                'options' => ['yes' => 'Yes', 'maybe' => 'Possibly', 'no' => 'No'],
                'required' => true,
            ],
            [
                'id'    => 'preparation',
                'type'  => 'scale',
                'label' => 'Was the intern’s academic preparation adequate for the role?',
                'required' => true,
            ],
            [
                'id'    => 'remarks',
                'type'  => 'textarea',
                'label' => 'Remarks for the University',
                'required' => false,
            ],
        ],
    ],

    // ------------------------------------------------------------------------
    // The academic tutor's form.
    //
    // UniME's scheda is the HOST's form; there is no published equivalent for
    // the university side, so this one is written from scratch. It uses the
    // same four-point scale so the two can be read side by side, and it asks
    // the tutor what the host cannot answer: whether the academic objectives
    // were met, whether the report is any good, and what should happen next.
    //
    // Replace it if your department has its own form.
    // ------------------------------------------------------------------------
    'professor_assessment' => [
        'title' => 'Academic tutor assessment',
        'for'   => 'Academic tutor',
        'intro' => 'Completed by the student’s academic tutor at the University.',
        'questions' => [
            [
                'id'    => 'respondent',
                'type'  => 'text',
                'label' => 'Your name',
                'required' => true,
            ],
            [
                'id'    => 'student',
                'type'  => 'text',
                'label' => 'Name of the student you are assessing',
                'required' => true,
            ],
            [
                'id'    => 'placement',
                'type'  => 'text',
                'label' => 'Name of the internship / placement',
                'required' => true,
            ],
            [
                'id'    => 'objectives',
                'type'  => 'scale',
                'label' => 'Were the academic learning objectives met?',
                'required' => true,
            ],
            [
                'id'    => 'report',
                'type'  => 'scale',
                'label' => 'Quality of the student’s final report',
                'required' => true,
            ],
            [
                'id'    => 'engagement',
                'type'  => 'scale',
                'label' => 'Engagement and independence shown during the internship',
                'required' => true,
            ],
            [
                'id'    => 'alignment',
                'type'  => 'scale',
                'label' => 'Alignment between the work done and the agreed project',
                'required' => true,
            ],
            [
                'id'    => 'outcome',
                'type'  => 'choice',
                'label' => 'Proposed outcome',
                'options' => [
                    'pass_distinction' => 'Pass with distinction',
                    'pass'             => 'Pass',
                    'revise'           => 'Needs further work',
                ],
                'required' => true,
            ],
            [
                'id'    => 'comments',
                'type'  => 'textarea',
                'label' => 'Comments',
                'required' => false,
            ],
        ],
    ],
];
