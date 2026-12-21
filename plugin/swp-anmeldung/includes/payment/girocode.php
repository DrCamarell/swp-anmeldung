<?php
/*
 * GiroCode (EPC QR) for registrations paid by bank transfer: in the confirmation mail (embedded image, mail becomes HTML + text),
 * on the page after submitting (SVG) and on the invoice PDF (vector). The purpose text is the existing reference
 * "invoice number + last name" - no new reference numbers.
 */

defined('ABSPATH') || defined('SWPA_TESTING') || exit;

const SWPA_GIROCODE_CID = 'swpa-girocode';

/** Purpose text for the transfer: invoice number + last name (as before in mail, PDF and {verwendungszweck}). */
function swpa_pay_reference(array $reg): string {
    return trim(($reg['invoice']['number'] ?? '') . ' ' . ($reg['data']['last'] ?? ''));
}

/** Amount still to pay in cents (0 if paid or nothing to pay). */
function swpa_pay_open_cents(array $reg): int {
    if (!empty($reg['paid']) || ($reg['status'] ?? 'registered') === 'cancelled') {
        return 0;
    }
    $total = max(0, (int) round((float) ($reg['total'] ?? 0) * 100));
    $id = (int) ($reg['id'] ?? 0);
    $alloc = $id && function_exists('swpa_pay_alloc_sums') ? (swpa_pay_alloc_sums([$id])[$id] ?? 0) : 0;   // partial bank payments
    return max(0, $total - $alloc);
}

/**
 * GiroCode data of a registration or null when none is shown (switched off, not a bank transfer, no invoice, test run,
 * nothing open, no valid IBAN). Bank data from the invoice's issuer snapshot (same as the invoice footer).
 * Returns ['qr' => SWPA_QR, 'payload', 'cents', 'reference', 'holder', 'iban', 'bic'].
 */
function swpa_girocode_for_reg(array $reg): ?array {
    $set = swpa_settings();
    if (($set['girocode'] ?? '1') === '0' || ($reg['data']['payment'] ?? '') !== 'transfer' || empty($reg['invoice']['number']) || !empty($reg['test'])) {
        return null;
    }
    $cents = swpa_pay_open_cents($reg);
    $is = array_replace($set, (array) ($reg['invoice']['issuer'] ?? []));
    return $cents > 0 ? swpa_girocode_build((string) $is['holder'], (string) $is['iban'], (string) $is['bic'], $cents, swpa_pay_reference($reg)) : null;
}

/** Build the QR for a transfer; null if the payload cannot be built. */
function swpa_girocode_build(string $holder, string $iban, string $bic, int $cents, string $reference): ?array {
    $payload = SWPA_Epc::payload($holder, $iban, $bic, $cents, $reference);
    if ($payload === '') {
        return null;
    }
    return ['qr' => new SWPA_QR($payload), 'payload' => $payload, 'cents' => $cents, 'reference' => SWPA_Epc::line($reference, 140),
            'holder' => SWPA_Epc::line($holder, 70), 'iban' => SWPA_Epc::iban($iban), 'bic' => SWPA_Epc::bic($bic)];
}

/** Bank data as text lines [label, value] next to the code. */
function swpa_girocode_lines(array $g, string $lang): array {
    $t = fn($de, $en) => swpa_t($lang, $de, $en);
    return array_values(array_filter([
        [$t('Kontoinhaber', 'Account holder'), $g['holder']],
        ['IBAN', trim(chunk_split($g['iban'], 4, ' '))],
        ['BIC', $g['bic']],
        [$t('Betrag', 'Amount'), swpa_money($g['cents'] / 100, $lang)],
        [$t('Verwendungszweck', 'Reference'), $g['reference']],
    ], fn($l) => $l[1] !== ''));
}

function swpa_girocode_title(string $lang): string {
    return swpa_t($lang, 'Mit Banking-App scannen', 'Scan with your banking app');
}

function swpa_girocode_hint(string $lang): string {
    return swpa_t($lang, 'GiroCode: Empfänger, IBAN, Betrag und Verwendungszweck werden automatisch ausgefüllt. Bitte vor dem Absenden prüfen.',
                         'GiroCode: recipient, IBAN, amount and reference are filled in automatically. Please check before sending.');
}

/** Data for the page after submitting (rendered by form.js). */
function swpa_girocode_response(array $g, string $lang): array {
    return ['svg' => $g['qr']->svg(200), 'title' => swpa_girocode_title($lang), 'hint' => swpa_girocode_hint($lang),
            'lines' => swpa_girocode_lines($g, $lang)];
}

/* ---------- mail: HTML part with the embedded code, text part unchanged ---------- */

/** HTML version of a plain text mail with the GiroCode block inserted at byte offset $pos (-1 = at the end). */
function swpa_girocode_mail_html(string $text, int $pos, array $g, string $lang): string {
    $pos = $pos < 0 || $pos > strlen($text) ? strlen($text) : $pos;
    $h = fn(string $s) => nl2br(htmlspecialchars($s, ENT_QUOTES, 'UTF-8'), false);
    $rows = '';
    foreach (swpa_girocode_lines($g, $lang) as [$k, $v]) {
        $rows .= '<tr><td style="padding:1px 10px 1px 0;color:#555">' . $h($k) . '</td><td style="padding:1px 0">' . $h($v) . '</td></tr>';
    }
    $block = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:10px 0 16px;border:1px solid #c8c8c8;border-radius:6px;background:#fff">'
        . '<tr><td style="padding:10px;vertical-align:top"><img src="cid:' . SWPA_GIROCODE_CID . '" width="170" height="170" alt="GiroCode" style="display:block;width:170px;height:170px"></td>'
        . '<td style="padding:10px 14px 10px 4px;vertical-align:top;font-size:13px;line-height:1.4"><strong style="font-size:14px">' . $h(swpa_girocode_title($lang)) . '</strong><br>'
        . $h(swpa_girocode_hint($lang)) . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:8px;font-size:13px">' . $rows . '</table></td></tr></table>';
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="margin:0;padding:0">'
        . '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.45;color:#111;max-width:700px">'
        . $h(substr($text, 0, $pos)) . $block . $h(substr($text, $pos)) . '</div></body></html>';
}

/** Turn a PHPMailer message into HTML + text with the code as inline image (cid). Kept free of WordPress for tests. */
function swpa_girocode_mail_apply($mailer, string $html, string $text, string $png): void {
    $mailer->isHTML(true);
    $mailer->Body = $html;
    $mailer->AltBody = $text;
    $mailer->addStringEmbeddedImage($png, SWPA_GIROCODE_CID, 'girocode.png', 'base64', 'image/png');
}

/** Register a one-time phpmailer_init hook for the next wp_mail(); returns the callback (remove it after sending). */
function swpa_girocode_mail_hook(string $text, int $pos, array $g, string $lang): callable {
    $html = swpa_girocode_mail_html($text, $pos, $g, $lang);
    $png = $g['qr']->png(5);
    $cb = function ($mailer) use ($html, $text, $png) {
        swpa_girocode_mail_apply($mailer, $html, $text, $png);
    };
    add_action('phpmailer_init', $cb);
    return $cb;
}

/* ---------- PDF ---------- */

/** Draw the code as vector squares on a white field ($side in mm including the quiet zone). */
function swpa_girocode_pdf($pdf, SWPA_QR $qr, float $x, float $y, float $side, int $quiet = 4): void {
    $m = $side / ($qr->size + 2 * $quiet);
    $pdf->SetFillColor(255, 255, 255);
    $pdf->Rect($x, $y, $side, $side, 'F');
    $pdf->SetFillColor(0, 0, 0);
    foreach ($qr->runs() as [$cx, $cy, $w]) {
        // a hair of overlap avoids light seams between rows in some PDF viewers
        $pdf->Rect($x + ($cx + $quiet) * $m, $y + ($cy + $quiet) * $m, $w * $m, $m + 0.01, 'F');
    }
}
