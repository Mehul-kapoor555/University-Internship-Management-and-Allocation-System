<?php
/**
 * PdfStamper — puts the signatures onto a PDF that already exists.
 *
 * Dompdf builds a PDF from HTML and can do nothing else; it cannot open a
 * finished file and add to it. That is what FPDI is for, and this class is the
 * seam between them:
 *
 *      Dompdf  ->  the agreement, unsigned
 *      FPDI    ->  the same agreement with everyone's marks drawn on it
 *
 * The marks arrive as strokes, not as a picture. Each stroke is a list of the
 * points the pen passed through, in coordinates relative to the page — 0,0 is
 * the top-left corner and 1,1 the bottom-right. Because they are relative, the
 * same strokes land in the same place whatever size the signer's screen was
 * and whatever paper size the PDF turns out to be.
 *
 * Replaying them as vector lines rather than stamping an image means the mark
 * stays sharp at any zoom, needs no GD, and lets FPDF sit underneath FPDI
 * instead of the far heavier TCPDF.
 *
 * Everything here degrades quietly: if the libraries are not installed,
 * available() returns false and the caller keeps the unsigned document rather
 * than failing in the middle of a demo.
 */
class PdfStamper
{
    /** Ink colour of a drawn signature — dark blue, like a real pen. */
    private const INK = [16, 42, 120];
    private const LINE_WIDTH_MM = 0.45;

    private static ?bool $loaded = null;

    /**
     * Are FPDF and FPDI both present?
     *
     * Mirrors how PdfGenerator checks for Dompdf: look for the file, require
     * it, then confirm the class actually came into existence.
     */
    public static function available(): bool
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $fpdf = __DIR__ . '/../lib/fpdf/fpdf.php';
        $fpdi = __DIR__ . '/../lib/fpdi/src/autoload.php';

        if (!is_file($fpdf) || !is_file($fpdi)) {
            return self::$loaded = false;
        }

        require_once $fpdf;
        require_once $fpdi;

        if (!class_exists('\\setasign\\Fpdi\\Fpdi')) {
            return self::$loaded = false;
        }

        require_once __DIR__ . '/stamper_pdf.php';
        return self::$loaded = class_exists('StamperPdf');
    }

    /**
     * Decode what the browser posted into a usable list of strokes.
     *
     * Anything malformed is dropped rather than trusted: a stroke must be a
     * list of at least two points, and every coordinate must be a number
     * inside the page. A single stray point is not a signature.
     *
     * @return array<int, array<int, array{0: float, 1: float}>>
     */
    public static function decodeStrokes(?string $json): array
    {
        if ($json === null || $json === '') return [];

        $raw = json_decode($json, true);
        if (!is_array($raw)) return [];

        $strokes = [];
        foreach ($raw as $stroke) {
            if (!is_array($stroke) || count($stroke) < 2) continue;

            $points = [];
            foreach ($stroke as $pt) {
                if (!is_array($pt) || count($pt) < 2) continue;
                $x = $pt[0]; $y = $pt[1];
                if (!is_numeric($x) || !is_numeric($y)) continue;
                $x = (float)$x; $y = (float)$y;
                if ($x < 0 || $x > 1 || $y < 0 || $y > 1) continue;
                $points[] = [$x, $y];
            }

            if (count($points) >= 2) {
                $strokes[] = $points;
            }
        }
        return $strokes;
    }

    /** Is there enough here to call a signature? */
    public static function looksLikeSignature(?string $json): bool
    {
        $strokes = self::decodeStrokes($json);
        if (!$strokes) return false;

        // One two-point stroke is a stray click-and-drag, not a mark.
        $points = 0;
        foreach ($strokes as $s) $points += count($s);
        return $points >= 6;
    }

    /**
     * Write $srcPath to $destPath with every signature drawn on page 1.
     *
     * @param array $signatures rows from lifecycle_signatures; only
     *                          stroke_data is read.
     * @return bool false if the libraries are missing or the source could not
     *              be read, in which case the caller keeps the unstamped file.
     */
    public static function stamp(string $srcPath, string $destPath, array $signatures): bool
    {
        if (!self::available() || !is_file($srcPath)) {
            return false;
        }

        // Gather the strokes first: if nobody has signed there is nothing to
        // do and the caller may as well keep the file Dompdf produced.
        $allStrokes = [];
        foreach ($signatures as $sig) {
            foreach (self::decodeStrokes($sig['stroke_data'] ?? null) as $stroke) {
                $allStrokes[] = $stroke;
            }
        }
        if (!$allStrokes) {
            return false;
        }

        try {
            $pdf = new StamperPdf();
            $pageCount = $pdf->setSourceFile($srcPath);

            for ($page = 1; $page <= $pageCount; $page++) {
                $tpl  = $pdf->importPage($page);
                $size = $pdf->getTemplateSize($tpl);

                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($tpl);

                // The agreement is one page and that is where people sign.
                // Later pages are carried through untouched.
                if ($page === 1) {
                    $pdf->roundStrokes();
                    $pdf->SetLineWidth(self::LINE_WIDTH_MM);
                    $pdf->SetDrawColor(self::INK[0], self::INK[1], self::INK[2]);

                    foreach ($allStrokes as $stroke) {
                        $n = count($stroke);
                        for ($i = 1; $i < $n; $i++) {
                            $pdf->Line(
                                $stroke[$i - 1][0] * $size['width'],
                                $stroke[$i - 1][1] * $size['height'],
                                $stroke[$i][0]     * $size['width'],
                                $stroke[$i][1]     * $size['height']
                            );
                        }
                    }
                }
            }

            $pdf->Output('F', $destPath);
            return is_file($destPath);

        } catch (\Throwable $e) {
            // A source PDF FPDI cannot parse, a disk that will not take the
            // file — either way the unsigned document is better than none.
            return false;
        }
    }
}
