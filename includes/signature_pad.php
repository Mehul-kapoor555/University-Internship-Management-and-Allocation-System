<?php
/**
 * includes/signature_pad.php — sign the document itself.
 *
 * The agreement is rendered into the page with PDF.js and a transparent canvas
 * sits exactly on top of it. You draw anywhere on the document, the same way
 * you would with a pen on paper, and what gets posted back is the strokes —
 * the points the pen passed through — not a picture.
 *
 * Coordinates are relative to the page: 0,0 is the top-left corner and 1,1 the
 * bottom-right. That makes them independent of the signer's screen size, of
 * the zoom, and of the paper size, so PdfStamper can replay them onto the PDF
 * and the mark lands exactly where it was drawn.
 *
 * If PDF.js or the stamping libraries are missing, this falls back to a plain
 * drawing box so a half-finished install cannot break a demo.
 *
 * Shared by all four approval surfaces. Set before including:
 *   $sigWorkflowId   int     the placement
 *   $sigTransition   string  the approval transition key
 *   $sigLabel        string  the button text
 *   $sigPdfUrl       string  URL of the agreement to sign (may be null)
 *   $sigExtra        array   optional extra hidden fields, name => value
 *
 * Posts: workflow_id, transition, signature (strokes as JSON), plus $sigExtra.
 */

if (!isset($sigPadSeq)) { $sigPadSeq = 0; }
$sigPadSeq++;
$sigId = 'sig' . $sigPadSeq;
$sigExtra = $sigExtra ?? [];
$sigPdfUrl = $sigPdfUrl ?? null;

// Bump this whenever this file changes. It is printed in the diagnostics below,
// so a screenshot tells you immediately whether the browser is running the
// current file or a cached copy of an older one.
const SIG_PAD_BUILD = '2026-11-17-f';

// PDF.js is only useful if it is actually installed and there is a PDF to show.
$sigLibMain   = is_file(__DIR__ . '/../assets/pdfjs/build/pdf.mjs');
$sigLibWorker = is_file(__DIR__ . '/../assets/pdfjs/build/pdf.worker.mjs');
$sigOnDoc = $sigLibMain
         && is_string($sigPdfUrl) && $sigPdfUrl !== ''
         && substr($sigPdfUrl, -4) === '.pdf';

// Everything the server knows, so the browser can print it alongside whatever
// it finds at its end. Between the two there is nowhere left for the fault to
// hide: either the URL is wrong here, or the file is missing, or the fetch
// fails, and the panel says which.
$sigDiag = [
    'build'            => SIG_PAD_BUILD,
    'pdf_url'          => $sigPdfUrl,            // null and "" are distinguishable in JSON
    'pdf_url_type'     => gettype($sigPdfUrl),
    'pdf_url_length'   => is_string($sigPdfUrl) ? strlen($sigPdfUrl) : null,
    'pdf_mjs_found'    => $sigLibMain,
    'pdf_worker_found' => $sigLibWorker,
    'viewer_enabled'   => $sigOnDoc,
];
?>
<form method="post" style="margin:14px 0 0;" onsubmit="return window.sigSubmit_<?= $sigId ?>();">
    <input type="hidden" name="workflow_id" value="<?= (int)$sigWorkflowId ?>">
    <input type="hidden" name="transition" value="<?= htmlspecialchars($sigTransition) ?>">
    <input type="hidden" name="signature" id="<?= $sigId ?>_data" value="">
    <?php foreach ($sigExtra as $k => $v): ?>
        <input type="hidden" name="<?= htmlspecialchars($k) ?>" value="<?= htmlspecialchars((string)$v) ?>">
    <?php endforeach; ?>

    <div style="font-size:13px;margin-bottom:8px;">
        <?php if ($sigOnDoc): ?>
            <strong>Sign the document.</strong> Draw your signature anywhere on the agreement below,
            the way you would on paper.
        <?php else: ?>
            <strong>Sign here.</strong> Draw your signature in the box below.
        <?php endif; ?>
    </div>

    <div id="<?= $sigId ?>_wrap"
         style="position:relative;display:inline-block;max-width:100%;border:1px solid var(--border-strong,#94a3b8);
                border-radius:6px;overflow:hidden;background:#fff;">
        <?php if ($sigOnDoc): ?>
            <canvas id="<?= $sigId ?>_doc" style="display:block;max-width:100%;"></canvas>
        <?php endif; ?>
        <canvas id="<?= $sigId ?>_ink"
                <?= $sigOnDoc ? 'style="position:absolute;top:0;left:0;max-width:100%;touch-action:none;cursor:crosshair;"'
                              : 'width="420" height="140" style="display:block;touch-action:none;cursor:crosshair;"' ?>></canvas>
    </div>

    <?php if ($sigOnDoc): ?>
        <div id="<?= $sigId ?>_loading" style="font-size:13px;color:var(--slate-light);margin-top:6px;">
            Loading the agreement…
        </div>
    <?php endif; ?>

    <!-- Always present, hidden until something goes wrong. -->
    <details id="<?= $sigId ?>_diag" style="display:none;margin-top:8px;">
        <summary style="cursor:pointer;font-size:12px;color:var(--slate);">Why the preview failed</summary>
        <pre id="<?= $sigId ?>_diagbody"
             style="font-size:11px;line-height:1.5;white-space:pre-wrap;word-break:break-all;
                    background:#f8f7f2;border:1px solid #e2e0d8;border-radius:6px;padding:10px;margin-top:6px;"></pre>
    </details>

    <div id="<?= $sigId ?>_err" style="display:none;color:#b91c1c;font-size:13px;margin-top:6px;">
        Please draw your signature before sending.
    </div>

    <div style="margin-top:10px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <button type="submit" class="btn btn-primary" style="width:auto;"><?= htmlspecialchars($sigLabel) ?></button>
        <button type="button" class="btn btn-secondary" style="width:auto;"
                onclick="window.sigUndo_<?= $sigId ?>();">Undo</button>
        <button type="button" id="<?= $sigId ?>_erasebtn" class="btn btn-secondary" style="width:auto;"
                onclick="window.sigErase_<?= $sigId ?>();">Eraser</button>
        <button type="button" class="btn btn-secondary" style="width:auto;"
                onclick="window.sigClear_<?= $sigId ?>();">Clear all</button>
        <span id="<?= $sigId ?>_mode" style="font-size:12px;color:var(--slate-light);"></span>
    </div>
</form>

<script<?= $sigOnDoc ? ' type="module"' : '' ?>>
<?php if ($sigOnDoc): ?>
import * as pdfjsLib from '<?= BASE_URL ?>/assets/pdfjs/build/pdf.mjs';
pdfjsLib.GlobalWorkerOptions.workerSrc = '<?= BASE_URL ?>/assets/pdfjs/build/pdf.worker.mjs';
<?php endif; ?>
(function () {
    var SERVER_DIAG = <?= json_encode($sigDiag,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
          | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    console.log('[signature pad] server says:', SERVER_DIAG);

    var ink = document.getElementById('<?= $sigId ?>_ink');
    var ctx = ink.getContext('2d');
    var strokes = [], current = null, drawing = false;
    var erasing = false;

    // The ink canvas is transparent and sits over a separate canvas holding the
    // page, so clearing and replaying the strokes never touches the document
    // underneath. That is what makes undo and the eraser possible at all: the
    // drawing is a list of strokes, not a flattened picture.
    function setPen() {
        ctx.lineWidth = 2;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.strokeStyle = '#102a78';
    }
    setPen();

    function redraw() {
        ctx.clearRect(0, 0, ink.width, ink.height);
        setPen();
        for (var i = 0; i < strokes.length; i++) {
            var s = strokes[i];
            ctx.beginPath();
            ctx.moveTo(s[0][0] * ink.width, s[0][1] * ink.height);
            for (var j = 1; j < s.length; j++) {
                ctx.lineTo(s[j][0] * ink.width, s[j][1] * ink.height);
            }
            ctx.stroke();
        }
    }

    // Points are stored relative to the canvas (0..1), never in pixels, so the
    // server can place them on any paper size and any zoom level.
    function pos(e) {
        var r = ink.getBoundingClientRect();
        var p = e.touches ? e.touches[0] : e;
        return { x: (p.clientX - r.left) / r.width, y: (p.clientY - r.top) / r.height };
    }
    function toPx(pt) { return { x: pt.x * ink.width, y: pt.y * ink.height }; }

    // The eraser removes a whole stroke, not pixels. That matches how the
    // signature is actually stored and sent to the server, and it is far
    // easier to use than trying to rub out a two-pixel line with a mouse:
    // touch any part of a stroke and the whole mark goes.
    var ERASE_RADIUS = 10;   // in canvas pixels

    function eraseAt(q) {
        var hx = q.x * ink.width, hy = q.y * ink.height;
        var removed = false;
        for (var i = strokes.length - 1; i >= 0; i--) {
            var s = strokes[i];
            for (var j = 0; j < s.length; j++) {
                var dx = s[j][0] * ink.width - hx;
                var dy = s[j][1] * ink.height - hy;
                if (dx * dx + dy * dy <= ERASE_RADIUS * ERASE_RADIUS) {
                    strokes.splice(i, 1);
                    removed = true;
                    break;
                }
            }
        }
        if (removed) redraw();
    }

    function start(e) {
        e.preventDefault();
        document.getElementById('<?= $sigId ?>_err').style.display = 'none';

        if (erasing) { drawing = true; eraseAt(pos(e)); return; }

        drawing = true;
        current = [];
        var q = pos(e);
        current.push([q.x, q.y]);
        var a = toPx(q);
        ctx.beginPath();
        ctx.moveTo(a.x, a.y);
    }
    function move(e) {
        if (!drawing) return;
        e.preventDefault();
        var q = pos(e);
        if (q.x < 0 || q.x > 1 || q.y < 0 || q.y > 1) return;

        if (erasing) { eraseAt(q); return; }

        current.push([q.x, q.y]);
        var a = toPx(q);
        ctx.lineTo(a.x, a.y);
        ctx.stroke();
    }
    function stop() {
        if (!drawing) return;
        drawing = false;
        if (!erasing && current && current.length > 1) { strokes.push(current); }
        current = null;
    }

    ink.addEventListener('mousedown', start);
    ink.addEventListener('mousemove', move);
    window.addEventListener('mouseup', stop);
    ink.addEventListener('touchstart', start, { passive: false });
    ink.addEventListener('touchmove', move, { passive: false });
    ink.addEventListener('touchend', stop);

    window.sigClear_<?= $sigId ?> = function () {
        strokes = []; current = null;
        redraw();
    };

    /** Take back the last mark drawn. */
    window.sigUndo_<?= $sigId ?> = function () {
        strokes.pop();
        redraw();
    };

    /** Switch between drawing and rubbing marks out. */
    window.sigErase_<?= $sigId ?> = function () {
        erasing = !erasing;
        var btn  = document.getElementById('<?= $sigId ?>_erasebtn');
        var note = document.getElementById('<?= $sigId ?>_mode');
        btn.className = erasing ? 'btn btn-primary' : 'btn btn-secondary';
        btn.textContent = erasing ? 'Eraser on' : 'Eraser';
        note.textContent = erasing ? 'Click a mark to remove it.' : '';
        ink.style.cursor = erasing ? 'cell' : 'crosshair';
    };

    window.sigSubmit_<?= $sigId ?> = function () {
        var points = 0;
        for (var i = 0; i < strokes.length; i++) { points += strokes[i].length; }
        if (points < 6) {
            document.getElementById('<?= $sigId ?>_err').style.display = 'block';
            return false;
        }
        document.getElementById('<?= $sigId ?>_data').value = JSON.stringify(strokes);
        return true;
    };

<?php if ($sigOnDoc): ?>
    // Render page 1 of the agreement, then lay the ink canvas exactly over it.
    var doc = document.getElementById('<?= $sigId ?>_doc');
    var wrap = document.getElementById('<?= $sigId ?>_wrap');
    var note = document.getElementById('<?= $sigId ?>_loading');

    // { url: ... }, never a bare string. PDF.js 6 made getDocument require a
    // parameter object; up to version 5 a plain string was silently turned
    // into { url: string } and that conversion is gone. Passing a string to v6
    // leaves url unset, which is exactly the "expected either `data`, `range`,
    // or `url` parameter" error. The object form works in every version.
    //
    // The value is written by json_encode rather than htmlspecialchars because
    // this is a JavaScript string, not HTML — and htmlspecialchars with
    // explicit flags silently returns an empty string on invalid UTF-8.
    pdfjsLib.getDocument({ url: <?= json_encode($sigPdfUrl,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
          | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> }).promise
        .then(function (pdf) { return pdf.getPage(1); })
        .then(function (page) {
            var unscaled = page.getViewport({ scale: 1 });
            var target = Math.min(wrap.parentElement.clientWidth || 760, 760);
            var viewport = page.getViewport({ scale: target / unscaled.width });

            doc.width = Math.floor(viewport.width);
            doc.height = Math.floor(viewport.height);
            ink.width = doc.width;
            ink.height = doc.height;
            ink.style.width = doc.width + 'px';
            ink.style.height = doc.height + 'px';
            // Resizing a canvas wipes it, so replay anything already drawn.
            redraw();

            note.style.display = 'none';
            return page.render({ canvasContext: doc.getContext('2d'), viewport: viewport }).promise;
        })
        .catch(function (err) {
            // The document could not be rendered — fall back to a plain box so
            // the signer is never stuck with nothing to draw on, and print
            // everything known about why. The panel is deliberately verbose:
            // one screenshot of it should be enough to fix the cause outright,
            // rather than another round of guessing.
            console.error('[signature pad] PDF preview failed:', err);

            note.textContent = 'The agreement preview could not be loaded, so sign in the box below.';
            note.style.color = '#b45309';
            doc.style.display = 'none';
            ink.style.position = 'static';
            ink.width = 420; ink.height = 140;
            ink.style.width = '420px'; ink.style.height = '140px';
            redraw();

            var lines = [];
            lines.push('error.name    : ' + (err && err.name ? err.name : '(none)'));
            lines.push('error.message : ' + (err && err.message ? err.message : String(err)));
            lines.push('pdfjs version : ' + (pdfjsLib.version || '(unknown)'));
            lines.push('worker src    : ' + pdfjsLib.GlobalWorkerOptions.workerSrc);
            lines.push('');
            lines.push('--- what the server passed in ---');
            for (var k in SERVER_DIAG) {
                lines.push(k.padEnd(16) + ': ' + JSON.stringify(SERVER_DIAG[k]));
            }

            var panel = document.getElementById('<?= $sigId ?>_diag');
            var body  = document.getElementById('<?= $sigId ?>_diagbody');
            panel.style.display = 'block';
            panel.open = true;
            body.textContent = lines.join('\n') + '\n\nchecking the files…';

            // Ask the server for each file in turn and report exactly what came
            // back. A 404 means a wrong path; an HTML content type means Apache
            // served an error page; text/plain on a .mjs is the MIME trap.
            function probe(label, url) {
                if (!url) { return Promise.resolve(label.padEnd(16) + ': (no url)'); }
                return fetch(url, { method: 'GET' })
                    .then(function (r) {
                        return label.padEnd(16) + ': HTTP ' + r.status + '  '
                             + (r.headers.get('content-type') || '(no content-type)');
                    })
                    .catch(function (e) { return label.padEnd(16) + ': fetch failed — ' + e.message; });
            }

            Promise.all([
                probe('pdf url', SERVER_DIAG.pdf_url),
                probe('pdf.mjs', <?= json_encode(BASE_URL . '/assets/pdfjs/build/pdf.mjs', JSON_UNESCAPED_SLASHES) ?>),
                probe('pdf.worker.mjs', <?= json_encode(BASE_URL . '/assets/pdfjs/build/pdf.worker.mjs', JSON_UNESCAPED_SLASHES) ?>)
            ]).then(function (results) {
                body.textContent = lines.join('\n') + '\n\n--- what the browser got ---\n'
                                 + results.join('\n');
            });
        });
<?php else: ?>
    // The viewer was never even attempted. Say why — a missing library and a
    // missing agreement URL are different problems with different fixes.
    (function () {
        var panel = document.getElementById('<?= $sigId ?>_diag');
        var body  = document.getElementById('<?= $sigId ?>_diagbody');
        var lines = ['The document viewer was not started.', ''];
        for (var k in SERVER_DIAG) {
            lines.push(k.padEnd(16) + ': ' + JSON.stringify(SERVER_DIAG[k]));
        }
        lines.push('');
        lines.push(SERVER_DIAG.pdf_mjs_found
            ? 'pdf.mjs was found, so the agreement URL is what is missing.'
            : 'pdf.mjs was NOT found at assets/pdfjs/build/pdf.mjs.');
        panel.style.display = 'block';
        body.textContent = lines.join('\n');
    })();
<?php endif; ?>
})();
</script>
