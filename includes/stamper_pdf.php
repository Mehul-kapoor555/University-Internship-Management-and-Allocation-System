<?php
/**
 * includes/stamper_pdf.php — a two-line subclass of FPDI.
 *
 * This file exists only because FPDF keeps its raw-output method protected and
 * offers no way to set the line cap and join. Without round caps a signature
 * drawn as a series of short straight lines shows square corners at every
 * change of direction, which looks like a bar chart rather than handwriting.
 *
 * It lives in its own file because the parent class does not exist until FPDF
 * and FPDI have been required, and PHP will not let a class declaration be
 * made conditionally inside a function. PdfStamper requires the two libraries
 * and then requires this.
 */

class StamperPdf extends \setasign\Fpdi\Fpdi
{
    /** Round the ends and the corners of every line drawn after this call. */
    public function roundStrokes(): void
    {
        $this->_out('1 J');   // line cap:  round
        $this->_out('1 j');   // line join: round
    }
}
