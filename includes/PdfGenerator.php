<?php
/**
 * PdfGenerator — Category-2 integration adapter around Dompdf.
 *
 * Callers hand it HTML and get back a written file path. If Dompdf is installed
 * (composer require dompdf/dompdf, autoloaded from vendor/) the output is a real
 * PDF. If Dompdf is not yet installed, the adapter degrades to writing the HTML
 * to a .html file with the same base name, so the surrounding workflow (and the
 * oral demo) never hard-crashes. The return value tells you which happened.
 *
 * Generated files live in  storage/documents/  at the project root.
 *
 * Dompdf only ever builds a PDF from scratch. Putting the signatures onto a
 * finished agreement is a different job and belongs to PdfStamper, which does
 * it through FPDI. See fromHtml().
 */
require_once __DIR__ . '/PdfStamper.php';

class PdfGenerator
{
    /**
     * The institution block printed at the top of every document.
     *
     * Edit these four values and every generated document follows — agreement,
     * revision notice, rejection notice and completion certificate all share
     * one letterhead.
     */
    private const LETTERHEAD = [
        'university' => ['Università', 'degli Studi di', 'Messina'],
        'department' => 'Dipartimento di Matematica, Informatica, Scienze Fisiche e Scienze della Terra',
        'address'    => ['Viale Stagno d’Alcontres, 31', '98166 Messina, Italia'],
        'web'        => 'www.unime.it',
    ];

    private const INK_BLUE = '#1F4E8C';

    /**
     * The university crest, as a data URI, or null if it has not been supplied.
     *
     * Drop the image at assets/images/unime-logo.png (or .jpg) and it appears
     * on every document. It is read into the HTML as a data URI rather than
     * linked, because Dompdf runs with remote loading disabled and a data URI
     * sidesteps the question of what its working directory is.
     *
     * No logo file means a text-only letterhead, not a broken document.
     */
    private static function logoDataUri(): ?string
    {
        $dir = __DIR__ . '/../assets/images';
        $candidates = [
            'unime-logo.png'  => 'image/png',
            'unime-logo.jpg'  => 'image/jpeg',
            'unime-logo.jpeg' => 'image/jpeg',
            'unime-logo.gif'  => 'image/gif',
        ];
        foreach ($candidates as $name => $mime) {
            $path = $dir . '/' . $name;
            if (is_file($path) && is_readable($path)) {
                $bytes = @file_get_contents($path);
                if ($bytes !== false && $bytes !== '') {
                    return 'data:' . $mime . ';base64,' . base64_encode($bytes);
                }
            }
        }
        return null;
    }

    /** CSS for the letterhead. Concatenated into each document's style block. */
    private static function letterheadCss(): string
    {
        $blue = self::INK_BLUE;
        return '@page{margin:34px 40px;}'
            . '.lh{width:100%;border-collapse:collapse;margin:0;}'
            . '.lh td{border:none;padding:0;vertical-align:middle;height:78px;}'
            . '.lh-seal{width:96px;}'
            . '.lh-seal img{width:84px;}'
            . '.lh-name{font-family:DejaVu Serif, Georgia, serif;font-size:20px;line-height:1.14;'
            . 'color:#111;padding-right:18px;}'
            . '.lh-dept{border-left:1px solid ' . $blue . ';padding-left:18px;width:45%;}'
            . '.lh-dept .d{font-family:DejaVu Serif, Georgia, serif;font-weight:bold;color:' . $blue . ';'
            . 'font-size:11px;line-height:1.3;}'
            . '.lh-dept .a{font-size:10px;color:#222;line-height:1.4;margin-top:3px;}'
            . '.lh-dept .w{color:' . $blue . ';font-size:10px;text-decoration:underline;}'
            . '.lh-rule{border-top:2px solid ' . $blue . ';margin:6px 0 22px;font-size:0;line-height:0;}';
    }

    /** The letterhead itself: crest, university, department block, blue rule. */
    private static function letterhead(): string
    {
        $e    = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $logo = self::logoDataUri();

        $seal = $logo !== null
            ? '<td class="lh-seal"><img src="' . $logo . '" alt=""></td>'
            : '';

        $name = implode('<br>', array_map($e, self::LETTERHEAD['university']));

        $addr = '';
        foreach (self::LETTERHEAD['address'] as $line) {
            $addr .= $e($line) . '<br>';
        }

        return '<table class="lh"><tr>'
            . $seal
            . '<td class="lh-name">' . $name . '</td>'
            . '<td class="lh-dept">'
            . '<div class="d">' . $e(self::LETTERHEAD['department']) . '</div>'
            . '<div class="a">' . $addr
            . '<span class="w">' . $e(self::LETTERHEAD['web']) . '</span></div>'
            . '</td>'
            . '</tr></table><div class="lh-rule"></div>';
    }

    private static function storageDir(): string
    {
        $dir = __DIR__ . '/../storage/documents';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /**
     * Dompdf can arrive two ways, and both are accepted:
     *
     *   1. Composer      ->  vendor/autoload.php
     *   2. Packaged zip  ->  lib/dompdf/autoload.inc.php
     *
     * Route 2 is the one that needs no Composer: the packaged release from
     * github.com/dompdf/dompdf/releases (dompdf_3-x-x.zip) is the only download
     * that ships an autoloader for dompdf AND its dependencies. Extract it so
     * that lib/dompdf/autoload.inc.php exists and this picks it up.
     */
    private static function dompdfAvailable(): bool
    {
        if (class_exists('Dompdf\\Dompdf')) {
            return true;
        }

        $candidates = [
            __DIR__ . '/../vendor/autoload.php',        // Composer
            __DIR__ . '/../lib/dompdf/autoload.inc.php', // packaged release
        ];
        foreach ($candidates as $autoload) {
            if (is_file($autoload)) {
                require_once $autoload;
                if (class_exists('Dompdf\\Dompdf')) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function archiveDir(): string
    {
        $dir = __DIR__ . '/../storage/documents/archive';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /**
     * Render HTML to a file, optionally with signatures drawn on it.
     *
     * Two libraries, two jobs. Dompdf turns the HTML into a PDF; it cannot do
     * anything to a PDF that already exists. PdfStamper then opens that PDF
     * through FPDI and draws each signer's strokes onto it.
     *
     * The document is therefore never edited in place and never accumulates
     * state — it is rebuilt from the placement data plus whichever signatures
     * are currently standing. That is what makes the rejection rule simple:
     * void the signatures, rebuild, and the agreement comes back clean.
     *
     * It is always written to the same path so links never break. The file it
     * replaces moves to storage/documents/archive/ with a timestamp.
     *
     * @param array $signatures rows from lifecycle_signatures, live ones only.
     * @return array{ok:bool, path:string, url:string, format:string, archived_path?:string}
     */
    public static function fromHtml(string $html, string $baseName, array $signatures = [],
                                    string $orientation = 'portrait'): array
    {
        $dir = self::storageDir();
        $safeBase = preg_replace('/[^A-Za-z0-9_\-]/', '_', $baseName);
        $ext = self::dompdfAvailable() ? 'pdf' : 'html';
        $path = $dir . '/' . $safeBase . '.' . $ext;

        $archivedPath = null;
        if (is_file($path)) {
            $archivedPath = self::archiveDir() . '/' . $safeBase . '_' . date('Ymd_His') . '.' . $ext;
            if (!@rename($path, $archivedPath)) {
                $archivedPath = null;
            }
        }

        if ($ext === 'pdf') {
            $dompdf = new \Dompdf\Dompdf(['isRemoteEnabled' => false]);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', $orientation === 'landscape' ? 'landscape' : 'portrait');
            $dompdf->render();
            $bytes = $dompdf->output();

            $stamped = false;
            if ($signatures) {
                // FPDI reads one file and writes another, so the unsigned PDF
                // goes to a scratch file first. If stamping fails for any
                // reason the unsigned document is still written — a demo that
                // shows an unsigned agreement beats one that shows an error.
                $tmp = $dir . '/.tmp_' . $safeBase . '_' . getmypid() . '.pdf';
                if (@file_put_contents($tmp, $bytes) !== false) {
                    $stamped = PdfStamper::stamp($tmp, $path, $signatures);
                    @unlink($tmp);
                }
            }
            if (!$stamped) {
                file_put_contents($path, $bytes);
            }
        } else {
            // Fallback: write the HTML so the document still exists and is viewable.
            file_put_contents($path, $html);
        }

        $out = ['ok' => true, 'path' => $path,
                'url' => 'storage/documents/' . $safeBase . '.' . $ext,
                'format' => $ext];
        if ($archivedPath !== null) {
            $out['archived_path'] = $archivedPath;
        }
        return $out;
    }

    /**
     * One signature cell on the agreement.
     *
     * The cell carries only the printed detail: the role, and for a signed one
     * the name and the moment it was signed. The handwritten mark is not in
     * here — it is drawn over the finished page by PdfStamper, wherever the
     * signer put it, exactly as a pen would land on paper.
     *
     * Which is the right division. The squiggle is unverifiable; it is the
     * name and timestamp, recorded against a signed-in user, that actually
     * carry the weight. Unsigned cells keep an empty rule, so the document
     * shows at a glance who has yet to approve.
     */
    private static function signatureCell(string $roleLabel, ?array $sig): string
    {
        if (!$sig) {
            return '<td><div class="sigbox"></div><div class="line"></div>'
                 . '<div class="role">' . htmlspecialchars($roleLabel, ENT_QUOTES) . '</div>'
                 . '<div class="when">Not yet signed</div></td>';
        }

        $name = htmlspecialchars((string)$sig['signer_name'], ENT_QUOTES);
        $when = date('d F Y, H:i', strtotime((string)$sig['signed_at']));

        return '<td><div class="sigbox"></div><div class="line"></div>'
             . '<div class="role">' . htmlspecialchars($roleLabel, ENT_QUOTES) . '</div>'
             . '<div class="who">' . $name . '</div>'
             . '<div class="when">Signed electronically, ' . htmlspecialchars($when, ENT_QUOTES) . '</div></td>';
    }

    /**
     * A simple one-page notice/certificate (revision notice, rejection notice,
     * completion certificate). Returns the full HTML document string; callers
     * pass it to fromHtml().
     */
    public static function simpleNotice(string $title, string $bodyHtml): string
    {
        $t = htmlspecialchars($title, ENT_QUOTES);
        $today = date('d F Y');
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . self::letterheadCss()
            . 'body{font-family:DejaVu Sans, Arial, sans-serif;font-size:13px;color:#111;}'
            . 'h1{font-family:DejaVu Serif, Georgia, serif;font-size:22px;color:' . self::INK_BLUE . ';margin:0 0 2px;}'
            . '.sub{color:#555;font-size:11px;margin-bottom:24px;}'
            . '.body{line-height:1.7;margin-top:16px;}'
            . '.foot{margin-top:60px;color:#666;font-size:11px;}'
            // A notice carries facts and a quoted reason, so it needs a little
            // of the agreement's structure without becoming the agreement.
            . 'table.facts{width:100%;border-collapse:collapse;margin:4px 0 18px;}'
            . 'table.facts td{padding:6px 8px;border:1px solid #ccc;vertical-align:top;font-size:12px;}'
            . 'table.facts td.k{background:#f3f4f6;width:42%;font-weight:bold;}'
            . 'table.facts td.q{background:#eef2f8;font-weight:bold;font-size:12px;}'
            . '.label{font-weight:bold;font-size:12px;margin:14px 0 4px;}'
            . 'blockquote{margin:0 0 16px;padding:10px 14px;background:#f8f7f2;'
            . 'border-left:3px solid ' . self::INK_BLUE . ';font-size:12px;line-height:1.6;}'
            . '</style></head><body>'
            . self::letterhead()
            . '<h1>' . $t . '</h1>'
            . '<div class="sub">University Internship Management System · ' . $today . '</div>'
            . '<div class="body">' . $bodyHtml . '</div>'
            . '<div class="foot">This document was generated automatically by the internship lifecycle engine.</div>'
            . '</body></html>';
    }

    /**
     * Concrete document: the internship placement agreement for one accepted
     * allocation. Pulls the student, offer, poster, supervisor and cycle, then
     * renders a formal one-page agreement.
     *
     * @return array{ok:bool, path?:string, url?:string, format?:string, error?:string}
     */
    /**
     * A completed assessment, rendered as a document.
     *
     * A submission that exists only as a row in form_submissions is invisible:
     * nobody opens a database to read an evaluation. This turns the answers
     * into the same kind of artefact as everything else in the placement — on
     * the letterhead, in the documents list, printable, keepable.
     *
     * The questions come from the same definition the web form renders, so a
     * label can never drift between the form someone filled and the document
     * that records it.
     */
    public static function assessmentReport(string $kind, array $answers, string $submittedBy, int $wfId): array
    {
        require_once __DIR__ . '/assessment_render.php';

        $form = assessmentForm($kind);
        if (!$form) {
            return ['ok' => false, 'path' => '', 'url' => '', 'format' => 'pdf'];
        }

        $e     = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $scale = assessmentScale();

        $rows = '';
        foreach ($form['questions'] as $q) {
            if ($q['id'] === 'respondent') {
                continue;                       // printed on the signature line
            }
            $value = $answers[$q['id']] ?? '';

            if ($q['type'] === 'grid') {
                $inner = '';
                foreach ($q['rows'] as $rowKey => $rowLabel) {
                    $code   = assessmentScaleCode($value[$rowKey] ?? '');
                    $inner .= '<tr><td class="k">' . $e($rowLabel) . '</td><td>'
                            . $e($code === '' ? '—' : $code . ' — ' . $scale[$code]) . '</td></tr>';
                }
                $rows .= '<tr><td class="q" colspan="2">' . $e($q['label']) . '</td></tr>' . $inner;
                continue;
            }

            $rows .= '<tr><td class="k">' . $e($q['label']) . '</td><td>'
                   . nl2br($e(assessmentReadable($q, $value))) . '</td></tr>';
        }

        $when = (string)($answers['_date'] ?? date('Y-m-d'));
        $via  = ($answers['_via'] ?? '') === 'google_form'
              ? 'submitted through a Google Form'
              : 'submitted through the internship portal';

        $body = '<table class="facts">' . $rows . '</table>'
              . '<p class="label">Completed by</p>'
              . '<blockquote>' . $e($submittedBy)
              . ' — ' . $e(date('d F Y', strtotime($when))) . '</blockquote>'
              . '<p style="font-size:10px;color:#666;">Recorded by the University Internship Management '
              . 'System, ' . $e($via) . ' opened from a single-placement link. The name above was entered '
              . 'by the person completing the form; this document is a record of a submission, not a '
              . 'signed declaration.</p>';

        $html = self::simpleNotice($form['title'][1], $body);
        return self::fromHtml($html, $kind . '_wf_' . $wfId);
    }

    /**
     * The certificate of completion, as a certificate rather than a memo.
     *
     * Everything else this class produces is correspondence: a notice, an
     * agreement, a record of a form. This one is the thing a student keeps,
     * frames, and attaches to a job application, so it is laid out as an
     * award — centred, bordered, on one landscape page, with the award
     * sentence set large and the administrative detail small and beneath it.
     *
     * It carries a reference number because a certificate nobody can verify
     * is decoration. The number is derived from the placement, so the
     * coordinator can look it up years later from the paper alone.
     */
    public static function completionCertificate(PDO $db, int $workflowId): array
    {
        $stmt = $db->prepare("
            SELECT w.id AS workflow_id,
                   o.title AS offer_title, o.location, o.duration_months, o.domain,
                   CONCAT(su.first_name,' ',su.last_name) AS student_name,
                   s.matricola, s.program,
                   COALESCE(c.company_name, CONCAT(pu.first_name,' ',pu.last_name)) AS host_name,
                   CONCAT(tu.first_name,' ',tu.last_name) AS tutor_name,
                   cy.name AS cycle_name
            FROM workflow_states w
            JOIN allocations a        ON a.id = w.allocation_id
            JOIN internship_offers o  ON o.id = a.offer_id
            JOIN students s           ON s.id = a.student_id
            JOIN users su             ON su.id = s.user_id
            JOIN users pu             ON pu.id = o.posted_by_user_id
            LEFT JOIN companies c     ON c.user_id = pu.id
            JOIN matching_rounds r    ON r.id = a.round_id
            JOIN academic_cycles cy   ON cy.id = r.cycle_id
            LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
            LEFT JOIN professors prof ON prof.id = sa.professor_id
            LEFT JOIN users tu        ON tu.id = prof.user_id
            WHERE w.id = ?
            LIMIT 1
        ");
        $stmt->execute([$workflowId]);
        $d = $stmt->fetch();
        if (!$d) {
            return ['ok' => false, 'path' => '', 'url' => '', 'format' => 'pdf'];
        }

        $e    = fn($v) => htmlspecialchars((string)($v ?? '—'), ENT_QUOTES);
        $logo = self::logoDataUri();
        $ref  = sprintf('UNIME/MIFT/%s/%04d', date('Y'), (int)$d['workflow_id']);
        $ink  = self::INK_BLUE;

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . '@page{margin:0;}'
            . 'body{font-family:DejaVu Serif, Georgia, serif;margin:0;color:#1a1a1a;}'
            // Two rules make the border: an outer rule in the house blue and a
            // hairline just inside it. Cheaper than a graphic and it survives
            // being printed on any office machine.
            . '.frame{border:7px solid ' . $ink . ';margin:12mm;padding:0;}'
            . '.inner{border:1px solid ' . $ink . ';margin:4mm;padding:11mm 14mm;text-align:center;}'
            . '.logo{height:52px;margin-bottom:8px;}'
            . '.uni{font-size:15px;letter-spacing:.4px;color:#111;margin:0;}'
            . '.dept{font-size:9.5px;color:' . $ink . ';margin:3px 0 0;letter-spacing:.3px;}'
            . '.rule{border-top:1px solid #d8d5cc;margin:11px auto 14px;width:62%;}'
            . '.title{font-size:27px;letter-spacing:3.5px;color:' . $ink . ';margin:0 0 2px;text-transform:uppercase;}'
            . '.subtitle{font-size:10.5px;letter-spacing:2px;color:#666;margin:0 0 16px;text-transform:uppercase;}'
            . '.awarded{font-size:11px;color:#444;font-style:italic;margin:0 0 5px;}'
            . '.name{font-size:31px;color:#111;margin:0 0 3px;}'
            . '.matricola{font-size:10px;color:#666;margin:0 0 14px;}'
            . '.cite{font-size:12.5px;line-height:1.65;color:#222;margin:0 auto 6px;width:84%;}'
            . '.cite strong{color:' . $ink . ';}'
            . 'table.detail{width:84%;margin:16px auto 0;border-collapse:collapse;font-family:DejaVu Sans,Arial,sans-serif;}'
            . 'table.detail td{font-size:9.5px;color:#555;padding:3px 8px;text-align:left;}'
            . 'table.detail td.k{color:#999;text-transform:uppercase;letter-spacing:.5px;width:33%;}'
            . '.feet{width:84%;margin:20px auto 0;border-collapse:collapse;'
            .   'font-family:DejaVu Sans,Arial,sans-serif;}'
            . '.feet td{width:50%;padding-top:4px;font-size:9px;color:#666;text-align:center;}'
            . '.sigline{border-top:1px solid #999;margin:0 10px 4px;height:26px;}'
            . '.ref{font-family:DejaVu Sans,Arial,sans-serif;font-size:8px;color:#999;'
            .   'margin-top:14px;letter-spacing:.5px;}'
            . '</style></head><body><div class="frame"><div class="inner">';

        if ($logo) {
            $html .= '<img class="logo" src="' . $logo . '" alt="">';
        }
        $html .= '<p class="uni">Universit&agrave; degli Studi di Messina</p>'
               . '<p class="dept">Dipartimento di Matematica, Informatica, Scienze Fisiche e Scienze della Terra</p>'
               . '<div class="rule"></div>'

               . '<p class="title">Certificate of Completion</p>'
               . '<p class="subtitle">Attestato di Compimento del Tirocinio</p>'

               . '<p class="awarded">This is to certify that</p>'
               . '<p class="name">' . $e($d['student_name']) . '</p>'
               . '<p class="matricola">Matricola ' . $e($d['matricola'])
               .   ' &middot; ' . $e($d['program']) . '</p>'

               . '<p class="cite">has successfully completed the curricular internship '
               . '<strong>' . $e($d['offer_title']) . '</strong>'
               . ' hosted by <strong>' . $e($d['host_name']) . '</strong>'
               . ', fulfilling the requirements of the academic internship programme '
               . 'and having received a satisfactory assessment from both the host '
               . 'supervisor and the academic tutor.</p>'

               . '<table class="detail">'
               . '<tr><td class="k">Host institution</td><td>' . $e($d['host_name']) . '</td></tr>'
               . '<tr><td class="k">Duration</td><td>' . (int)$d['duration_months'] . ' months</td></tr>'
               . '<tr><td class="k">Location</td><td>' . $e($d['location']) . '</td></tr>'
               . '<tr><td class="k">Academic tutor</td><td>' . $e($d['tutor_name']) . '</td></tr>'
               . '<tr><td class="k">Academic cycle</td><td>' . $e($d['cycle_name']) . '</td></tr>'
               . '</table>'

               . '<table class="feet"><tr>'
               . '<td><div class="sigline"></div>Internship Coordinator<br>Dipartimento MIFT</td>'
               . '<td><div class="sigline"></div>Messina, ' . $e(date('d F Y')) . '</td>'
               . '</tr></table>'

               . '<p class="ref">Certificate reference ' . $e($ref)
               . ' &middot; issued by the University Internship Management System</p>'

               . '</div></div></body></html>';

        return self::fromHtml($html, 'certificate_wf_' . $workflowId, [], 'landscape');
    }

    public static function placementAgreement(PDO $db, int $allocationId, array $signatures = []): array
    {
        $stmt = $db->prepare("
            SELECT a.id AS allocation_id, a.decision,
                   o.title AS offer_title, o.description AS offer_description,
                   o.domain, o.type, o.location, o.duration_months,
                   CONCAT(su.first_name,' ',su.last_name) AS student_name,
                   s.matricola, s.program,
                   CONCAT(pu.first_name,' ',pu.last_name) AS poster_name,
                   c.name AS cycle_name,
                   CONCAT(supu.first_name,' ',supu.last_name) AS supervisor_name,
                   prof.department AS supervisor_department
            FROM allocations a
            JOIN internship_offers o ON o.id = a.offer_id
            JOIN students s          ON s.id = a.student_id
            JOIN users su            ON su.id = s.user_id
            JOIN users pu            ON pu.id = o.posted_by_user_id
            JOIN matching_rounds r   ON r.id = a.round_id
            JOIN academic_cycles c   ON c.id = r.cycle_id
            LEFT JOIN supervisor_assignments sa ON sa.allocation_id = a.id
            LEFT JOIN professors prof ON prof.id = sa.professor_id
            LEFT JOIN users supu      ON supu.id = prof.user_id
            WHERE a.id = ?
            LIMIT 1
        ");
        $stmt->execute([$allocationId]);
        $d = $stmt->fetch();

        if (!$d) {
            return ['ok' => false, 'error' => 'Allocation not found.'];
        }
        if ($d['decision'] !== 'accepted') {
            return ['ok' => false, 'error' => 'Agreement is only available for accepted placements.'];
        }

        $e = fn($v) => htmlspecialchars((string)($v ?? '—'), ENT_QUOTES);
        $today = date('d F Y');

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . self::letterheadCss()
            . 'body{font-family:DejaVu Sans, Arial, sans-serif;font-size:12px;color:#111;}'
            . 'h1{font-family:DejaVu Serif, Georgia, serif;font-size:21px;color:' . self::INK_BLUE . ';margin:0 0 3px;}'
            . '.sub{color:#555;font-size:11px;margin-bottom:20px;}'
            . 'table{width:100%;border-collapse:collapse;margin:14px 0;}'
            . 'td{padding:6px 8px;border:1px solid #ccc;vertical-align:top;}'
            . 'td.k{background:#f3f4f6;width:34%;font-weight:bold;}'
            . '.sign{margin-top:28px;} .sign td{border:none;padding:0 14px 26px 0;width:50%;}'
            . '.sigbox{height:54px;}'
            . '.line{border-top:1px solid #000;width:88%;}'
            . '.role{font-weight:bold;font-size:11px;padding-top:3px;}'
            . '.who{font-size:11px;}'
            . '.when{color:#666;font-size:10px;}'
            . '</style></head><body>'
            . self::letterhead()
            . '<h1>Internship Placement Agreement</h1>'
            . '<div class="sub">University Internship Management System · ' . $e($d['cycle_name'])
            . ' · Issued ' . $e($today) . '</div>'
            . '<p>This agreement records the internship placement matched and confirmed '
            . 'through the University Internship Management System.</p>'
            . '<table>'
            . '<tr><td class="k">Student</td><td>' . $e($d['student_name'])
            . ' (matricola ' . $e($d['matricola']) . ')</td></tr>'
            . '<tr><td class="k">Programme</td><td>' . $e($d['program']) . '</td></tr>'
            . '<tr><td class="k">Placement</td><td>' . $e($d['offer_title']) . '</td></tr>'
            . '<tr><td class="k">Type</td><td>' . $e($d['type'] === 'research' ? 'Research' : 'Company') . '</td></tr>'
            . '<tr><td class="k">Domain</td><td>' . $e($d['domain']) . '</td></tr>'
            . '<tr><td class="k">Location</td><td>' . $e($d['location']) . '</td></tr>'
            . '<tr><td class="k">Duration</td><td>' . $e($d['duration_months']) . ' month(s)</td></tr>'
            . '<tr><td class="k">Offered by</td><td>' . $e($d['poster_name']) . '</td></tr>'
            . '<tr><td class="k">Academic tutor</td><td>' . $e($d['supervisor_name'])
            . ($d['supervisor_department'] ? ' (' . $e($d['supervisor_department']) . ')' : '') . '</td></tr>'
            . '</table>'
            . '<p><strong>Placement description.</strong> ' . $e($d['offer_description']) . '</p>'
            . '<p>By signing below, the parties confirm the placement described above and agree '
            . 'to the standard internship terms of the University. Signatures are given in order: '
            . 'the student first, then the supervisor, then the academic tutor, then the coordinator.</p>'
            . '<table class="sign"><tr>'
            . self::signatureCell('Student', $signatures['student'] ?? null)
            . self::signatureCell('Supervisor (host)', $signatures['supervisor'] ?? null)
            . '</tr><tr>'
            . self::signatureCell('Academic tutor', $signatures['tutor'] ?? null)
            . self::signatureCell('Internship coordinator', $signatures['coordinator'] ?? null)
            . '</tr></table>'
            . '<div style="margin-top:18px;color:#666;font-size:10px;">'
            . 'Signatures above were drawn in the University Internship Management System and recorded '
            . 'against the signed-in user and the time shown. They are electronic acknowledgements, '
            . 'not qualified electronic signatures.'
            . '</div>'
            . '</body></html>';

        return self::fromHtml($html, 'agreement_alloc_' . $allocationId, $signatures);
    }
}
