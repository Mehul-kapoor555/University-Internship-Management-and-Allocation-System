<?php
/**
 * ============================================================================
 * INTERNSHIP LIFECYCLE STATE MACHINE — ENGINE (Layer 2)
 * ============================================================================
 * Generic FSM interpreter for one accepted placement. Architectural twin of
 * CycleStateMachine: reads the declarative definition, drives transitions,
 * writes an audit row, and fires side effects. The cycle engine's side effects
 * run scoring and matching; this engine's side effects generate documents,
 * dispatch forms, and send email through the Phase-2 adapters.
 *
 * Differences from the cycle engine, all per the report:
 *   - Guards are BINARY (allowed / not allowed), not three-valued. There is no
 *     integrity checker; a transition is either legal from the current state or
 *     it is not.
 *   - Actions fire ON ENTRY to a state (generate a document, dispatch a form).
 *   - One special transition (submit_final) fires only when the FINAL_DOCS join
 *     of three independent submissions is complete.
 * ============================================================================
 */

require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/PdfGenerator.php';

class LifecycleStateMachine
{
    private PDO $db;
    private array $definition;

    // The three submissions the FINAL_DOCS join waits on.
    private const FINAL_SET = ['final_report', 'company_evaluation', 'professor_assessment'];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->definition = require __DIR__ . '/lifecycle_state_machine.php';
    }

    // ---- QUERIES -----------------------------------------------------------

    public function stateDef(string $state): ?array
    {
        return $this->definition[$state] ?? null;
    }

    public function loadByAllocation(int $allocationId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM workflow_states WHERE allocation_id = ? LIMIT 1");
        $stmt->execute([$allocationId]);
        return $stmt->fetch() ?: null;
    }

    public function loadByToken(string $token): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM workflow_states WHERE correlation_token = ? LIMIT 1");
        $stmt->execute([$token]);
        return $stmt->fetch() ?: null;
    }

    public function loadById(int $workflowId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM workflow_states WHERE id = ? LIMIT 1");
        $stmt->execute([$workflowId]);
        return $stmt->fetch() ?: null;
    }

    public function availableTransitions(string $state): array
    {
        return $this->definition[$state]['transitions'] ?? [];
    }

    /** The whole definition, in declaration order — used to list states in order. */
    public function allStates(): array
    {
        return $this->definition;
    }

    public function history(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT t.*, CONCAT(u.first_name,' ',u.last_name) AS triggered_by_name
            FROM lifecycle_transitions t
            LEFT JOIN users u ON u.id = t.triggered_by
            WHERE t.workflow_id = ?
            ORDER BY t.created_at ASC
        ");
        $stmt->execute([$workflowId]);
        return $stmt->fetchAll();
    }

    // ---- SIGNATURES --------------------------------------------------------
    //
    // An approval is given by drawing a signature. The drawing is stored as a
    // base64 PNG and stamped onto the agreement, which is re-rendered from
    // scratch every time — Dompdf builds PDFs from HTML and cannot edit one,
    // so "adding a signature" is really "render the whole document again with
    // one more signature on it".
    //
    // Which role signs in which state. The state decides, not the page, so a
    // page cannot record a signature in the wrong slot.
    private const SIGNER_ROLE = [
        'doc_pending'                  => 'student',
        'revising'                     => 'student',
        'awaiting_supervisor_approval' => 'supervisor',
        'awaiting_tutor_approval'      => 'tutor',
        'awaiting_coord_approval'      => 'coordinator',
    ];

    public static function signerRoleFor(string $state): ?string
    {
        return self::SIGNER_ROLE[$state] ?? null;
    }

    /** Signatures still standing on this placement, keyed by role. */
    public function liveSignatures(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT * FROM lifecycle_signatures
            WHERE workflow_id = ? AND voided_at IS NULL
            ORDER BY signed_at ASC
        ");
        $stmt->execute([$workflowId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[$row['role']] = $row;
        }
        return $out;
    }

    /**
     * Record one signature.
     *
     * What arrives is the pen strokes drawn on the document, as JSON, in
     * coordinates relative to the page. PdfStamper checks it is a plausible
     * mark rather than a stray click before it is stored, so an empty page can
     * never be filed as a signature.
     */
    public function recordSignature(int $workflowId, string $role, ?int $userId,
                                    string $signerName, string $strokeData): bool
    {
        if (!PdfStamper::looksLikeSignature($strokeData)) return false;

        $this->db->prepare("
            INSERT INTO lifecycle_signatures
                (workflow_id, role, user_id, signer_name, stroke_data)
            VALUES (?, ?, ?, ?, ?)
        ")->execute([$workflowId, $role, $userId, $signerName, $strokeData]);
        return true;
    }

    /**
     * The whole point of this method: sign, then move.
     *
     * Pages call this instead of fire() for an approval, so the signature is
     * always recorded before the transition. The on-entry action of whichever
     * state comes next re-renders the agreement, so the next person opens a
     * document that already carries this signature.
     */
    public function approveWithSignature(int $workflowId, string $transitionKey,
                                         int $userId, string $signerName,
                                         string $strokeData, ?string $comment = null): array
    {
        $wf = $this->loadById($workflowId);
        if (!$wf) return ['ok' => false, 'reason' => 'Placement not found', 'new_state' => null];

        $role = self::signerRoleFor($wf['current_state']);
        if ($role === null) {
            return ['ok' => false,
                    'reason' => 'Nothing is waiting to be signed at this stage.',
                    'new_state' => null];
        }

        // Check the transition is legal BEFORE recording anything. Without
        // this a resubmitted form — a browser reload after signing — would
        // file a second mark against whatever state the placement had already
        // moved to, putting one person's signature in another person's slot.
        if (!isset($this->definition[$wf['current_state']]['transitions'][$transitionKey])) {
            return ['ok' => false,
                    'reason' => 'That step has already been taken.',
                    'new_state' => null];
        }

        if (!$this->recordSignature($workflowId, $role, $userId, $signerName, $strokeData)) {
            return ['ok' => false,
                    'reason' => 'That signature did not come through. Please draw it again.',
                    'new_state' => null];
        }

        return $this->fire($workflowId, $transitionKey, 'user', $userId, $comment);
    }

    // ---- SPAWN -------------------------------------------------------------

    /**
     * Create one lifecycle instance per accepted placement in a cycle that does
     * not already have one. Returns the number spawned. Called after the cycle
     * finalises (or after supervisor assignment). Idempotent.
     */
    public function spawnForCycle(int $cycleId): int
    {
        $stmt = $this->db->prepare("
            SELECT a.id AS allocation_id
            FROM allocations a
            JOIN matching_rounds r ON r.id = a.round_id
            WHERE r.cycle_id = ?
              AND a.decision = 'accepted'
              AND a.id NOT IN (SELECT allocation_id FROM workflow_states)
        ");
        $stmt->execute([$cycleId]);
        $rows = $stmt->fetchAll();

        $spawned = 0;
        foreach ($rows as $row) {
            $token = bin2hex(random_bytes(16)); // 32 hex chars
            $this->db->prepare("
                INSERT INTO workflow_states (allocation_id, correlation_token, current_state, spawned_at)
                VALUES (?, ?, 'allocated', NOW())
            ")->execute([(int)$row['allocation_id'], $token]);
            $spawned++;
        }
        return $spawned;
    }

    // ---- MAIN OPERATION ----------------------------------------------------

    /**
     * Attempt a transition on one placement.
     *
     * @param int         $workflowId
     * @param string      $transitionKey
     * @param string      $source  'user' | 'webhook' | 'system'
     * @param int|null    $userId  triggering user (null for webhook)
     * @param string|null $comment
     * @return array{ok:bool, reason:?string, new_state:?string}
     */
    public function fire(int $workflowId, string $transitionKey,
                         string $source = 'user', ?int $userId = null,
                         ?string $comment = null): array
    {
        $wf = $this->loadById($workflowId);
        if (!$wf) return ['ok' => false, 'reason' => 'Placement not found', 'new_state' => null];

        $current = $wf['current_state'];
        $stateDef = $this->definition[$current] ?? null;
        if (!$stateDef) return ['ok' => false, 'reason' => "Unknown state: $current", 'new_state' => null];

        $trans = $stateDef['transitions'][$transitionKey] ?? null;
        if (!$trans) {
            return ['ok' => false,
                    'reason' => "Transition '$transitionKey' not allowed from '$current'",
                    'new_state' => null];
        }

        $target = $trans['target'];

        $this->db->beginTransaction();
        try {
            // 1. Advance the state.
            $this->db->prepare("UPDATE workflow_states SET current_state = ? WHERE id = ?")
                     ->execute([$target, $workflowId]);

            // 2. Audit the transition.
            $this->db->prepare("
                INSERT INTO lifecycle_transitions
                    (workflow_id, from_state, to_state, transition, triggered_by, trigger_source, comment)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([$workflowId, $current, $target, $transitionKey, $userId, $source, $comment]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            return ['ok' => false, 'reason' => 'Transition failed: ' . $e->getMessage(), 'new_state' => null];
        }

        // 3. Fire ON-ENTRY actions for the new state (outside the state-update
        //    transaction: document/email side effects should not roll back the
        //    state change, and each records its own audit trail).
        $this->runEntryActions($workflowId, $target);

        return ['ok' => true, 'reason' => null, 'new_state' => $target];
    }

    // ---- WEBHOOK CORRELATION (report §8.5.6) -------------------------------

    /**
     * Record a form submission and, if it satisfies the placement's current
     * state, fire the corresponding transition. Returns a structured result the
     * FormReceiver turns into an HTTP response.
     *
     * Only one state still waits on a form. The agreement used to arrive this
     * way too, but approvals are signatures now and signatures are given in
     * the app, where the system knows exactly who is signing. What is left is
     * the closing paperwork, which is data collection rather than approval —
     * and one of its three submitters, the person at the host who actually
     * supervised the student day to day, may have no account at all.
     *
     *   final_docs + one of the three  -> record; fire submit_final iff the
     *                                     join is complete
     */
    public function handleSubmission(array $wf, string $formKind,
                                     ?string $submittedBy, ?string $payloadJson): array
    {
        $state = $wf['current_state'];
        $workflowId = (int)$wf['id'];

        // Record the submission first (every valid submission is logged).
        $this->db->prepare("
            INSERT INTO form_submissions (workflow_id, form_kind, submitted_by, payload)
            VALUES (?, ?, ?, ?)
        ")->execute([$workflowId, $formKind, $submittedBy, $payloadJson]);

        // An assessment that exists only as a row in form_submissions is
        // invisible — nobody opens a database to read an evaluation. Render it
        // as a document so it sits in the placement's file with everything
        // else, printable and keepable.
        $answers = json_decode((string)$payloadJson, true);
        if (is_array($answers) && in_array($formKind, ['company_evaluation', 'professor_assessment'], true)) {
            $res = PdfGenerator::assessmentReport(
                $formKind, $answers, (string)($submittedBy ?? 'Unknown'), $workflowId
            );
            if (!empty($res['ok'])) {
                $this->recordDocument($workflowId, $formKind, $res);
            }
        }

        // Route by (state, formKind).
        if ($state === 'final_docs' && in_array($formKind, self::FINAL_SET, true)) {
            // The join: fire submit_final only when all three kinds are present.
            if ($this->finalJoinComplete($workflowId)) {
                $r = $this->fire($workflowId, 'submit_final', 'webhook', null, 'All final documents received');
                return ['status' => 'fired', 'transition' => 'submit_final', 'new_state' => $r['new_state']];
            }
            return ['status' => 'recorded',
                    'transition' => null,
                    'new_state' => $state,
                    'note' => 'Final document recorded; waiting on remaining submissions.'];
        }

        return ['status' => 'ignored',
                'transition' => null,
                'new_state' => $state,
                'note' => "Submission '$formKind' does not apply in state '$state'."];
    }

    /**
     * The student's final report arrives as an uploaded PDF, not a form.
     *
     * It is still one leg of the same three-way join. Whether a submission
     * came over the webhook or through an upload makes no difference to the
     * machine: it is recorded in form_submissions like any other, and the join
     * is re-checked the same way. Only the door it came through differs.
     *
     * @param array $file one entry from $_FILES
     * @return array{ok:bool, reason:?string, fired:bool}
     */
    public function uploadFinalReport(int $workflowId, int $userId, string $submitterName, array $file): array
    {
        $fail = fn(string $why) => ['ok' => false, 'reason' => $why, 'fired' => false];

        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return $fail($file['error'] === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
                ? 'That file is too large to upload.'
                : 'The file did not upload. Please try again.');
        }
        if (($file['size'] ?? 0) <= 0 || $file['size'] > 10 * 1024 * 1024) {
            return $fail('The report must be a PDF of 10 MB or less.');
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            return $fail('That upload could not be verified.');
        }

        // Accept a PDF and nothing else, checked by content rather than by the
        // name the browser supplied: every PDF begins with %PDF-.
        $head = (string)@file_get_contents($file['tmp_name'], false, null, 0, 5);
        if (strncmp($head, '%PDF-', 5) !== 0) {
            return $fail('That file is not a PDF.');
        }

        $wf = $this->loadById($workflowId);
        if (!$wf || $wf['current_state'] !== 'final_docs') {
            return $fail('This placement is not collecting final documents right now.');
        }

        // The stored name is ours, never the uploader's, so nothing from the
        // outside reaches the filesystem path.
        $dir = __DIR__ . '/../storage/documents';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $dest = $dir . '/final_report_wf_' . $workflowId . '.pdf';

        if (is_file($dest)) {
            $archive = $dir . '/archive';
            if (!is_dir($archive)) @mkdir($archive, 0775, true);
            @rename($dest, $archive . '/final_report_wf_' . $workflowId . '_' . date('Ymd_His') . '.pdf');
        }
        if (!@move_uploaded_file($file['tmp_name'], $dest)) {
            return $fail('The report could not be saved. Check the storage folder is writable.');
        }

        $this->recordDocument($workflowId, 'final_report',
            ['ok' => true, 'path' => $dest, 'format' => 'pdf']);

        $this->db->prepare("
            INSERT INTO form_submissions (workflow_id, form_kind, submitted_by, payload)
            VALUES (?, 'final_report', ?, ?)
        ")->execute([$workflowId, $submitterName, 'Uploaded as a PDF.']);

        // Same join, same rule: the submission that completes the set releases
        // the placement, whichever of the three it happens to be.
        if ($this->finalJoinComplete($workflowId)) {
            $this->fire($workflowId, 'submit_final', 'user', $userId, 'All final documents received');
            return ['ok' => true, 'reason' => null, 'fired' => true];
        }
        return ['ok' => true, 'reason' => null, 'fired' => false];
    }

    /**
     * The FINAL_DOCS join is complete when at least one submission of EACH of
     * the three required kinds has been recorded for this placement.
     */
    public function finalJoinComplete(int $workflowId): bool
    {
        $stmt = $this->db->prepare("
            SELECT DISTINCT form_kind FROM form_submissions
            WHERE workflow_id = ? AND form_kind IN ('final_report','company_evaluation','professor_assessment')
        ");
        $stmt->execute([$workflowId]);
        $have = array_column($stmt->fetchAll(), 'form_kind');
        return count(array_intersect(self::FINAL_SET, $have)) === count(self::FINAL_SET);
    }

    /**
     * Every assessment and report received for this placement.
     *
     * The join helpers only answer "what is still missing", and only while the
     * placement sits in final_docs. That left a real hole: an assessment that
     * arrived early, or one whose PDF failed to render, was recorded in the
     * database and shown nowhere at all — so a supervisor who had just filled
     * in a form saw no sign it had landed, and neither did anyone else.
     *
     * This answers the other half of the question, in any state.
     */
    public function submissions(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT form_kind, submitted_by, created_at
            FROM form_submissions
            WHERE workflow_id = ?
            ORDER BY created_at ASC, id ASC
        ");
        $stmt->execute([$workflowId]);
        return $stmt->fetchAll();
    }

    // ---- THE FULL RECORD ---------------------------------------------------
    //
    // Everything above shows a role what it needs: the live agreement, the
    // signatures standing now, what is still missing. The coordinator closing
    // a placement needs the opposite — the whole file, superseded drafts and
    // voided signatures included, because the question being answered is
    // whether this internship really happened as described, and a version
    // that was withdrawn is part of that answer.
    //
    // These three are deliberately not filtered. Nothing calls them except
    // the coordinator's placement file.

    /** Every submission with its answers, newest last. */
    public function submissionsWithAnswers(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT id, form_kind, submitted_by, payload, created_at
            FROM form_submissions
            WHERE workflow_id = ?
            ORDER BY created_at ASC, id ASC
        ");
        $stmt->execute([$workflowId]);

        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $decoded = json_decode((string)$r['payload'], true);
            $r['answers'] = is_array($decoded) ? $decoded : [];
        }
        return $rows;
    }

    /** Every document ever generated, superseded drafts included. */
    public function allDocuments(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT * FROM generated_documents
            WHERE workflow_id = ?
            ORDER BY id ASC
        ");
        $stmt->execute([$workflowId]);
        return $stmt->fetchAll();
    }

    /** Every signature ever given, including those voided by a revision. */
    public function allSignatures(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT s.*, CONCAT(u.first_name,' ',u.last_name) AS user_name
            FROM lifecycle_signatures s
            LEFT JOIN users u ON u.id = s.user_id
            WHERE s.workflow_id = ?
            ORDER BY s.signed_at ASC, s.id ASC
        ");
        $stmt->execute([$workflowId]);
        return $stmt->fetchAll();
    }

    /** Human wording for a form kind, for the UI. */
    public static function submissionLabel(string $kind): string
    {
        return [
            'company_evaluation'   => 'Host supervisor’s evaluation',
            'professor_assessment' => 'Academic tutor’s assessment',
            'final_report'         => 'Student’s final report',
        ][$kind] ?? str_replace('_', ' ', $kind);
    }

    /** Which of the three final kinds are still missing (for dashboards). */
    public function finalJoinMissing(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT DISTINCT form_kind FROM form_submissions
            WHERE workflow_id = ? AND form_kind IN ('final_report','company_evaluation','professor_assessment')
        ");
        $stmt->execute([$workflowId]);
        $have = array_column($stmt->fetchAll(), 'form_kind');
        return array_values(array_diff(self::FINAL_SET, $have));
    }

    // ---- ON-ENTRY ACTIONS --------------------------------------------------

    private function runEntryActions(int $workflowId, string $state): void
    {
        $def = $this->definition[$state] ?? null;
        if (!$def || empty($def['on_entry'])) return;

        $ctx = $this->loadContext($workflowId);
        if (!$ctx) return;

        foreach ($def['on_entry'] as $action) {
            try {
                $this->{$action}($workflowId, $ctx);
            } catch (Throwable $e) {
                // A failed side effect must not crash the transition — a
                // placement should still advance if an email bounces. But
                // swallowing silently cost a whole evening once: a typo in the
                // certificate's query threw, the catch ate it, and the only
                // symptom was a closed internship with no certificate and no
                // error anywhere. Leave a trace.
                error_log(sprintf(
                    'lifecycle on_entry %s failed for workflow %d: %s',
                    $action, $workflowId, $e->getMessage()
                ));
            }
        }
    }

    /** Pull the people and offer around a placement, plus the correlation token. */
    private function loadContext(int $workflowId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT w.id AS workflow_id, w.correlation_token, w.allocation_id,
                   a.student_id, a.offer_id,
                   su.id AS student_user_id, su.email AS student_email,
                   CONCAT(su.first_name,' ',su.last_name) AS student_name,
                   o.title AS offer_title, o.posted_by_user_id,
                   pu.id AS poster_user_id, pu.email AS poster_email,
                   CONCAT(pu.first_name,' ',pu.last_name) AS poster_name,
                   supu.id AS prof_user_id, supu.email AS prof_email,
                   CONCAT(supu.first_name,' ',supu.last_name) AS prof_name
            FROM workflow_states w
            JOIN allocations a        ON a.id = w.allocation_id
            JOIN students s           ON s.id = a.student_id
            JOIN users su             ON su.id = s.user_id
            JOIN internship_offers o  ON o.id = a.offer_id
            JOIN users pu             ON pu.id = o.posted_by_user_id
            LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
            LEFT JOIN professors prof ON prof.id = sa.professor_id
            LEFT JOIN users supu      ON supu.id = prof.user_id
            WHERE w.id = ?
            LIMIT 1
        ");
        $stmt->execute([$workflowId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * The link for one placement and one form kind, built absolute.
     *
     * These go into email, which is read somewhere else entirely, so a
     * path-only link would be useless. webhook_config decides whether it
     * points at a Google Form or at this project's own form; nothing here
     * needs to know which.
     */
    private function formLink(array $ctx, string $formKind): string
    {
        if (function_exists('assessmentFormLinkAbsolute')) {
            return assessmentFormLinkAbsolute($formKind, (string)$ctx['correlation_token'], [
                'student'   => $ctx['student_name'] ?? '',
                'placement' => $ctx['offer_title']  ?? '',
            ]);
        }
        $base = defined('FORM_BASE_URL') ? FORM_BASE_URL : (BASE_URL . '/simulate-form.php');
        return $base . '?token=' . urlencode($ctx['correlation_token']) . '&kind=' . urlencode($formKind);
    }

    /**
     * One live document per kind, an archive behind it.
     *
     * The agreement is re-rendered on every approval, so without this the
     * document list would grow a new "agreement" row each time. Instead the
     * previous row is pointed at the archived copy and marked superseded, and
     * the new row takes the stable live path. Pages list only live rows.
     */
    private function recordDocument(int $workflowId, string $docType, array $res): void
    {
        if (empty($res['ok'])) return;

        if (!empty($res['archived_path'])) {
            $this->db->prepare("
                UPDATE generated_documents
                SET file_path = ?, superseded_at = NOW()
                WHERE workflow_id = ? AND doc_type = ? AND superseded_at IS NULL
            ")->execute([$res['archived_path'], $workflowId, $docType]);
        } else {
            $this->db->prepare("
                UPDATE generated_documents SET superseded_at = NOW()
                WHERE workflow_id = ? AND doc_type = ? AND superseded_at IS NULL
            ")->execute([$workflowId, $docType]);
        }

        $this->db->prepare("
            INSERT INTO generated_documents (workflow_id, doc_type, file_path, format)
            VALUES (?, ?, ?, ?)
        ")->execute([$workflowId, $docType, $res['path'] ?? '', $res['format'] ?? 'pdf']);
    }

    /**
     * What one person did with this document, and nothing else.
     *
     * The coordinator and the student see the whole chain. An approver sees
     * only their own part of it: when the document reached them, and what they
     * did with it. No state names, no other parties, no sense of where it went
     * next — that is deliberate, and it is the same reason their button no
     * longer names the next recipient. An approver needs to judge the document
     * in front of them, not follow its journey.
     *
     * @param string $arrivalState the state that means "it reached your desk"
     * @return array<int, array{what:string, when:string, comment:?string}>
     */
    public function personalHistory(int $workflowId, int $userId, string $arrivalState): array
    {
        $stmt = $this->db->prepare("
            SELECT transition, to_state, triggered_by, comment, created_at
            FROM lifecycle_transitions
            WHERE workflow_id = ? AND (to_state = ? OR triggered_by = ?)
            ORDER BY id ASC
        ");
        $stmt->execute([$workflowId, $arrivalState, $userId]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $mine = ((int)$row['triggered_by'] === $userId);

            if ($mine) {
                $what = str_contains((string)$row['transition'], 'reject')
                    ? 'You sent it back for correction'
                    : 'You signed it and sent it on';
            } elseif ($row['to_state'] === $arrivalState) {
                $what = 'The document reached you for approval';
            } else {
                continue;
            }

            $out[] = [
                'what'    => $what,
                'when'    => (string)$row['created_at'],
                'comment' => $mine ? ($row['comment'] ?? null) : null,
            ];
        }
        return $out;
    }

    /**
     * Rebuild the agreement now, without moving the placement.
     *
     * The document is normally rendered on entry to a state, which means a
     * change to the template — a new letterhead, a corrected address — does
     * not reach placements that are sitting still. Their file on disk stays as
     * it was until something moves them.
     *
     * This re-runs the same generator with the same live signatures, so the
     * result is identical to what the next transition would have produced. The
     * old file is archived exactly as it would be normally.
     */
    public function rebuildAgreement(int $workflowId): bool
    {
        $ctx = $this->loadContext($workflowId);
        if (!$ctx) return false;

        $this->generate_agreement($workflowId, $ctx);
        return true;
    }

    /**
     * Web URL of the agreement as it stands, or null if none has been made.
     * The signing pages hand this to the signature pad, which renders it with
     * PDF.js so the signer draws on the document itself.
     *
     * It points at document.php rather than at the file. storage/ is closed to
     * Apache, so the delivery script is the only way in, and it checks that the
     * person asking is connected to this placement before sending anything.
     * PDF.js fetches it from the same origin, so the session travels with the
     * request and nothing extra is needed to make the preview work.
     */
    public function agreementUrl(int $workflowId): ?string
    {
        foreach ($this->documents($workflowId) as $d) {
            if ($d['doc_type'] === 'agreement') {
                return BASE_URL . '/document.php?id=' . (int)$d['id'];
            }
        }
        return null;
    }

    /** Documents currently in force for this placement. */
    public function documents(int $workflowId): array
    {
        $stmt = $this->db->prepare("
            SELECT * FROM generated_documents
            WHERE workflow_id = ? AND superseded_at IS NULL
            ORDER BY id ASC
        ");
        $stmt->execute([$workflowId]);
        return $stmt->fetchAll();
    }

    // --- document generators ---

    /**
     * Render the agreement carrying every signature standing right now. Fired
     * on entry to each state in the approval chain, so the document the next
     * person opens always shows what the previous people signed.
     */
    private function generate_agreement(int $wfId, array $ctx): void
    {
        $res = PdfGenerator::placementAgreement(
            $this->db, (int)$ctx['allocation_id'], $this->liveSignatures($wfId)
        );
        $this->recordDocument($wfId, 'agreement', $res);
    }

    /**
     * A signature must never sit on a document that changed after it was
     * given, so a bounce back to the student voids every one of them and the
     * chain restarts from the supervisor. Voided, not deleted: the audit trail
     * should still show what was signed and when.
     */
    private function void_signatures(int $wfId, array $ctx): void
    {
        $this->db->prepare("
            UPDATE lifecycle_signatures SET voided_at = NOW()
            WHERE workflow_id = ? AND voided_at IS NULL
        ")->execute([$wfId]);
    }

    /**
     * The revision notice has to stand on its own.
     *
     * Whoever reads it later — the student now, an administrator months from
     * now — should be able to tell what was sent back, who sent it back, when,
     * and why, without opening anything else. The reason is the whole point of
     * the document, so it is quoted rather than summarised.
     */
    private function generate_revision_notice(int $wfId, array $ctx): void
    {
        // The transition that caused this is the most recent one into
        // 'revising'; it carries both the reason and who gave it.
        $stmt = $this->db->prepare("
            SELECT t.*, CONCAT(u.first_name,' ',u.last_name) AS by_name, u.role AS by_role
            FROM lifecycle_transitions t
            LEFT JOIN users u ON u.id = t.triggered_by
            WHERE t.workflow_id = ? AND t.to_state = 'revising'
            ORDER BY t.id DESC LIMIT 1
        ");
        $stmt->execute([$wfId]);
        $t = $stmt->fetch() ?: [];

        $roleLabel = [
            'supervisor_reject' => 'the supervisor at the host',
            'tutor_reject'      => 'the academic tutor',
            'coord_reject'      => 'the internship coordinator',
        ][$t['transition'] ?? ''] ?? 'an approver';

        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

        $rows = '<table class="facts">'
            . '<tr><td class="k">Student</td><td>' . $e($ctx['student_name']) . '</td></tr>'
            . '<tr><td class="k">Placement</td><td>' . $e($ctx['offer_title']) . '</td></tr>'
            . '<tr><td class="k">Sent back by</td><td>'
            . $e($t['by_name'] ?? 'Unknown') . ' — ' . $e($roleLabel) . '</td></tr>'
            . '<tr><td class="k">Date</td><td>'
            . $e(isset($t['created_at']) ? date('d F Y, H:i', strtotime($t['created_at'])) : date('d F Y, H:i'))
            . '</td></tr>'
            . '</table>';

        $reason = trim((string)($t['comment'] ?? ''));
        $reasonBlock = $reason !== ''
            ? '<p class="label">Reason given</p><blockquote>' . $e($reason) . '</blockquote>'
            : '<p class="label">Reason given</p><blockquote>No reason was recorded.</blockquote>';

        $body = $rows . $reasonBlock
            . '<p>Every signature on the agreement has been cleared, including the student’s, because '
            . 'the document itself is going to change. A signature must not remain on a document that '
            . 'was altered after it was given.</p>'
            . '<p>The student corrects what is described above, signs the agreement again, and it returns '
            . 'to the approvers in the usual order. Any discussion about the correction takes place '
            . 'outside this system.</p>';

        $html = PdfGenerator::simpleNotice('Revision Requested', $body);
        $res = PdfGenerator::fromHtml($html, 'revision_wf_' . $wfId);
        $this->recordDocument($wfId, 'revision_notice', $res);
    }

    /**
     * Tell the student in the application itself, not only by email.
     *
     * In demo mode email goes to a table nobody is watching, so a rejection
     * reached the student only if they happened to reload their placement
     * page. The bell is where they actually look.
     */
    private function notify_student_revision(int $wfId, array $ctx): void
    {
        // notify() lives in auth.php, which every page loads. The webhook
        // endpoint does not, and never reaches this state — but a guard costs
        // nothing and keeps a future caller from fataling here.
        if (empty($ctx['student_user_id']) || !function_exists('notify')) return;

        $stmt = $this->db->prepare("
            SELECT comment FROM lifecycle_transitions
            WHERE workflow_id = ? AND to_state = 'revising'
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$wfId]);
        $reason = trim((string)($stmt->fetchColumn() ?: ''));

        notify(
            $this->db,
            (int)$ctx['student_user_id'],
            'Your agreement was sent back',
            $reason !== ''
                ? 'Correction needed for "' . $ctx['offer_title'] . '": ' . $reason
                : 'Correction needed for "' . $ctx['offer_title'] . '". Open My placement for details.',
            'warning',
            BASE_URL . '/student/my-placement.php'
        );
    }

    /** The placement was abandoned outright — the student should hear that too. */
    private function notify_student_rejected(int $wfId, array $ctx): void
    {
        if (empty($ctx['student_user_id']) || !function_exists('notify')) return;

        notify(
            $this->db,
            (int)$ctx['student_user_id'],
            'Your placement was closed',
            'The placement "' . $ctx['offer_title'] . '" was closed without completing. '
            . 'Contact the internship coordinator if you need to discuss it.',
            'error',
            BASE_URL . '/student/my-placement.php'
        );
    }

    private function generate_rejection_notice(int $wfId, array $ctx): void
    {
        $html = PdfGenerator::simpleNotice('Placement Rejected',
            'The placement "' . htmlspecialchars($ctx['offer_title']) . '" for ' . htmlspecialchars($ctx['student_name'])
            . ' has been rejected and will not proceed.');
        $res = PdfGenerator::fromHtml($html, 'rejection_wf_' . $wfId);
        $this->recordDocument($wfId, 'rejection_notice', $res);
    }

    private function generate_certificate(int $wfId, array $ctx): void
    {
        // The certificate reads the placement itself rather than the context
        // this action is handed, because it prints more than a name and a
        // title: host, duration, tutor, cycle. If the lookup fails there is
        // still a certificate, just a plainer one — a completed internship
        // should never end with no document at all.
        $res = PdfGenerator::completionCertificate($this->db, $wfId);

        if (empty($res['ok'])) {
            $html = PdfGenerator::simpleNotice('Certificate of Completion',
                'This certifies that ' . htmlspecialchars($ctx['student_name'])
                . ' has successfully completed the internship "'
                . htmlspecialchars($ctx['offer_title']) . '".');
            $res = PdfGenerator::fromHtml($html, 'certificate_wf_' . $wfId);
        }

        $this->recordDocument($wfId, 'completion_certificate', $res);
    }

    // --- email actions ---
    //
    // Each one tells the next person in the approval chain that the agreement
    // is on their desk. None of them carries a form link any more: approvals
    // are signatures, and signatures are given in the app.

    private function email_student_agreement(int $wfId, array $ctx): void
    {
        if (!$ctx['student_user_id']) return;
        $body = Mailer::wrap('Your internship agreement is ready',
            '<p>Your placement <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> is ready. '
            . 'Open <em>My placement</em>, read the agreement, check the details are correct, '
            . 'and sign it. It then goes to the supervisor.</p>');
        Mailer::sendToUser($this->db, (int)$ctx['student_user_id'],
            'Your internship agreement is ready to sign', $body, 'lifecycle_agreement');
    }

    private function email_supervisor_approve(int $wfId, array $ctx): void
    {
        if (empty($ctx['poster_user_id'])) return;
        $body = Mailer::wrap('Approval needed',
            '<p>' . htmlspecialchars($ctx['student_name']) . ' has signed the agreement for '
            . '<strong>' . htmlspecialchars($ctx['offer_title']) . '</strong>, the placement you are hosting. '
            . 'Open <em>Placements I host</em> to read it and sign.</p>');
        Mailer::sendToUser($this->db, (int)$ctx['poster_user_id'],
            'Internship agreement awaiting your approval', $body, 'lifecycle_supervisor_approval');
    }

    private function email_tutor_approve(int $wfId, array $ctx): void
    {
        if (empty($ctx['prof_user_id'])) return;
        $body = Mailer::wrap('Approval needed',
            '<p>The agreement for <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> '
            . '(' . htmlspecialchars($ctx['student_name']) . ') has been signed by the student and the supervisor. '
            . 'It is waiting on you as academic tutor.</p>');
        Mailer::sendToUser($this->db, (int)$ctx['prof_user_id'],
            'Internship agreement awaiting your approval', $body, 'lifecycle_tutor_approval');
    }

    private function email_coordinator_approve(int $wfId, array $ctx): void
    {
        $coord = $this->db->query("SELECT id FROM users WHERE role='coordinator' LIMIT 1")->fetch();
        if (!$coord) return;
        $body = Mailer::wrap('Coordinator approval needed',
            '<p>The agreement for <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> '
            . '(' . htmlspecialchars($ctx['student_name']) . ') has been signed by the student, the supervisor '
            . 'and the academic tutor. Yours is the last signature before the internship starts.</p>');
        Mailer::sendToUser($this->db, (int)$coord['id'],
            'Placement awaiting coordinator approval', $body, 'lifecycle_coord_approval');
    }

    private function email_coordinator_final_approve(int $wfId, array $ctx): void
    {
        $coord = $this->db->query("SELECT id FROM users WHERE role='coordinator' LIMIT 1")->fetch();
        if (!$coord) return;
        $body = Mailer::wrap('Final approval needed',
            '<p>All three closing documents for <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> '
            . '(' . htmlspecialchars($ctx['student_name']) . ') have been received. '
            . 'You have the final say on whether the internship is complete.</p>');
        Mailer::sendToUser($this->db, (int)$coord['id'],
            'Internship awaiting your final approval', $body, 'lifecycle_final_approval');
    }

    private function email_all_activated(int $wfId, array $ctx): void
    {
        $body = Mailer::wrap('Internship active',
            '<p>The placement <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> is now active.</p>');
        foreach (['student_user_id', 'poster_user_id', 'prof_user_id'] as $k) {
            if (!empty($ctx[$k])) {
                Mailer::sendToUser($this->db, (int)$ctx[$k], 'Internship is now active', $body, 'lifecycle_active');
            }
        }
    }

    private function email_final_form_links(int $wfId, array $ctx): void
    {
        // Student -> final report, company -> evaluation, professor -> assessment.
        $targets = [
            'student_user_id' => ['final_report', 'Submit your final report'],
            'poster_user_id'  => ['company_evaluation', 'Submit your company evaluation'],
            'prof_user_id'    => ['professor_assessment', 'Submit your assessment'],
        ];
        foreach ($targets as $k => [$kind, $subject]) {
            if (empty($ctx[$k])) continue;
            $link = $this->formLink($ctx, $kind);
            $body = Mailer::wrap($subject,
                '<p>For the placement <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong>, '
                . 'please submit your part of the closing documentation:</p>'
                . '<p><a href="' . htmlspecialchars($link) . '">Open the form</a></p>');
            Mailer::sendToUser($this->db, (int)$ctx[$k], $subject, $body, 'lifecycle_final_docs');
        }
    }

    private function email_student_revision(int $wfId, array $ctx): void
    {
        if (!$ctx['student_user_id']) return;
        $body = Mailer::wrap('Your agreement was sent back',
            '<p>Your agreement for <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> '
            . 'has been sent back for correction. The reason is on your placement page.</p>'
            . '<p>All signatures on the agreement have been cleared, including yours, '
            . 'because the document is going to change. Correct what was raised, sign again, '
            . 'and it will go back round the approvers.</p>');
        Mailer::sendToUser($this->db, (int)$ctx['student_user_id'],
            'Your internship agreement was sent back', $body, 'lifecycle_revision');
    }

    private function email_rejection(int $wfId, array $ctx): void
    {
        $body = Mailer::wrap('Placement rejected',
            '<p>The placement <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> has been rejected.</p>');
        foreach (['student_user_id', 'poster_user_id'] as $k) {
            if (!empty($ctx[$k])) {
                Mailer::sendToUser($this->db, (int)$ctx[$k], 'Placement rejected', $body, 'lifecycle_rejected');
            }
        }
    }

    private function email_certificate(int $wfId, array $ctx): void
    {
        $body = Mailer::wrap('Internship complete',
            '<p>Congratulations. The placement <strong>' . htmlspecialchars($ctx['offer_title']) . '</strong> is complete. '
            . 'The completion certificate is attached.</p>');
        foreach (['student_user_id', 'poster_user_id', 'prof_user_id'] as $k) {
            if (!empty($ctx[$k])) {
                Mailer::sendToUser($this->db, (int)$ctx[$k], 'Internship complete — certificate issued', $body, 'lifecycle_closed');
            }
        }
    }
}
