<?php
/* GiroCode in the confirmation mail (HTML + text, inline image) and on the invoice PDF. */

use PHPUnit\Framework\TestCase;

final class GirocodeTest extends TestCase {
    private function code(): array {
        $g = swpa_girocode_build('Testverein e.V.', 'DE21 1234 5678 0000 0123 45', 'TESTDEXX', 4000, 'TST-TDS2027-007 Muster');
        $this->assertNotNull($g);
        return $g;
    }

    public function testMailHtmlInsertsBlockAtPositionAndEscapes(): void {
        $text = "Hallo <Erika>,\nIBAN: …\n\nTipp: GiroCode\n\nViele Grüße";
        $pos = strpos($text, 'Viele');
        $html = swpa_girocode_mail_html($text, $pos, $this->code(), 'de');
        $this->assertStringContainsString('Hallo &lt;Erika&gt;,<br>', $html);
        $this->assertStringContainsString('src="cid:swpa-girocode"', $html);
        $this->assertLessThan(strpos($html, 'Viele Grüße'), strpos($html, 'cid:swpa-girocode'));
        $this->assertGreaterThan(strpos($html, 'Tipp: GiroCode'), strpos($html, 'cid:swpa-girocode'));
        $this->assertStringContainsString('Mit Banking-App scannen', $html);
        $this->assertStringContainsString('DE21 1234 5678 0000 0123 45', $html);
        $this->assertStringContainsString('40,00 €', $html);
    }

    public function testPhpMailerGetsHtmlTextAndInlineImage(): void {
        $wp = swpa_test_wp_dir();
        if ($wp === '') {
            $this->markTestSkipped('local test WordPress not found');
        }
        require_once $wp . '/wp-includes/PHPMailer/Exception.php';
        require_once $wp . '/wp-includes/PHPMailer/PHPMailer.php';
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->CharSet = 'UTF-8';
        $m->setFrom('events@example.org');
        $m->addAddress('erika@example.org');
        $m->Subject = 'Anmeldung';
        $m->Body = 'alt';
        $text = "Hallo Erika,\nbitte überweisen.\n";
        $g = $this->code();
        swpa_girocode_mail_apply($m, swpa_girocode_mail_html($text, -1, $g, 'de'), $text, $g['qr']->png(5));
        $m->addStringAttachment('%PDF-1.3 test', 'Rechnung.pdf', 'base64', 'application/pdf');
        $this->assertTrue($m->preSend());
        $mime = $m->getSentMIMEMessage();
        $this->assertStringContainsString('multipart/mixed', $mime);
        $this->assertStringContainsString('multipart/alternative', $mime);
        $this->assertStringContainsString('multipart/related', $mime);
        $this->assertStringContainsString('Content-ID: <swpa-girocode>', $mime);
        $this->assertStringContainsString('Content-Type: image/png', $mime);
        $this->assertStringContainsString('Content-Disposition: inline', $mime);
        $this->assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $mime);
        $this->assertStringContainsString('Rechnung.pdf', $mime);
    }

    /** Drawing on the PDF: the filled squares must give back exactly the QR matrix. */
    public function testPdfDrawingReproducesMatrix(): void {
        $g = $this->code();
        $qr = $g['qr'];
        $pdf = new class {
            public array $rects = [];
            public function SetFillColor(...$c): void {}
            public function Rect(float $x, float $y, float $w, float $h, string $style = ''): void {
                $this->rects[] = [$x, $y, $w, $h];
            }
        };
        $side = 30.0;
        swpa_girocode_pdf($pdf, $qr, 20, 100, $side);
        $this->assertSame([20.0, 100.0, $side, $side], array_map('floatval', $pdf->rects[0]), 'white field first');
        $m = $side / ($qr->size + 8);
        $got = array_fill(0, $qr->size, array_fill(0, $qr->size, false));
        foreach (array_slice($pdf->rects, 1) as [$x, $y, $w, $h]) {
            $cx = (int) round(($x - 20) / $m) - 4;
            $cy = (int) round(($y - 100) / $m) - 4;
            for ($i = 0; $i < (int) round($w / $m); $i++) {
                $got[$cy][$cx + $i] = true;
            }
        }
        $this->assertSame($qr->modules, $got);
    }
}
