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
