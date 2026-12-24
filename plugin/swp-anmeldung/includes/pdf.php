<?php
/* Invoice PDF class; loaded only after lib/fpdf.php (see swpa_invoice_render). */

defined('ABSPATH') || exit;

/** FPDF with letterhead background and footer on every page. */
class SWPA_PDF extends FPDF {
    public $bg = '';
    public $footerFn = null;

    function Header() {
        if ($this->bg !== '') {
            $w = 150;
            $this->Image($this->bg, (210 - $w) / 2, 75, $w);
        }
    }

    function Footer() {
        if ($this->footerFn) {
            ($this->footerFn)($this);
        }
    }
}

/** Letterhead of invoice and gift ticket: lettering/name and lines right-aligned, logos to the right of it. */
function swpa_pdf_letterhead(FPDF $pdf, array $is, float $L, float $W): void {
    // letterhead: lettering/name and lines right-aligned, logos to the right of it
    $x = fn($s) => swpa_pdf_txt((string) $s);
    $F = 'Times';
    $logos = array_values(array_filter([swpa_settings_image($is, 'img_logo1'), swpa_settings_image($is, 'img_logo2')]));
    $logoH = 16;
    $logoX = $L + $W;
    foreach (array_reverse($logos) as $img) {
        $sz = @getimagesize($img);
        $w = $sz && $sz[1] > 0 ? $logoH * $sz[0] / $sz[1] : $logoH;
        $logoX -= $w;
        $pdf->Image($img, $logoX, 12, $w, $logoH);
        $logoX -= 3;
    }
    $textR = $logos ? $logoX : $L + $W;      // right edge of the header text
    $pdf->SetXY($L, 12);
    $lettering = swpa_settings_image($is, 'img_lettering');
    if ($lettering !== '' && ($sz = @getimagesize($lettering)) && $sz[1] > 0) {
        $h = 5.5;
        $w = min($textR - $L, $h * $sz[0] / $sz[1]);
        $pdf->Image($lettering, $textR - $w, 12, $w, $w * $sz[1] / $sz[0]);
        $pdf->SetY(12 + $h + 0.8);
    } else {
        $pdf->SetFont($F, 'B', 14);
        $pdf->Cell($textR - $L, 6.5, $x($is['name']), 0, 1, 'R');
    }
    $pdf->SetFont($F, '', 9);
    foreach (preg_split('/\R/', trim((string) $is['letter_lines'])) as $line) {
        if (trim($line) !== '') {
            $pdf->Cell($textR - $L, 3.8, $x(trim($line)), 0, 1, 'R');
        }
    }
}
