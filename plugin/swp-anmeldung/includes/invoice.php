<?php
/* Invoices: gap-free number per year (PREFIX2027-0001), PDF generated on demand with FPDF (nothing stored as file). */

defined('ABSPATH') || exit;

function swpa_invoice_next_number(): string {
    swpa_lock('invoice');
    $year = wp_date('Y');
    $seq = get_option('swpa_invoice_seq', []);
    $seq = is_array($seq) ? $seq : [];
    $n = (int) ($seq[$year] ?? 0) + 1;
    $seq[$year] = $n;
    update_option('swpa_invoice_seq', $seq, false);
    swpa_unlock('invoice');
    return sprintf('%s%s-%04d', swpa_settings()['prefix'], $year, $n);
}

/** Create the invoice record once per registration (number, date, issuer snapshot). */
function swpa_invoice_create(int $id): ?array {
    $reg = swpa_reg_get($id);
    if (!$reg) {
        return null;
    }
    if ($reg['invoice']) {
        return $reg['invoice'];
    }
    $inv = ['number' => swpa_invoice_next_number(), 'date' => wp_date('Y-m-d'), 'issuer' => swpa_settings()];
    update_post_meta($id, '_swpa_invoice', $inv);
    return $inv;
}

/** Give a registration a new invoice number (e.g. after the amount changed). The old one is kept in _swpa_invoice_history. */
function swpa_invoice_reissue(int $id, ?float $old_total = null): ?array {
    $reg = swpa_reg_get($id);
    if (!$reg) {
        return null;
    }
    if ($reg['invoice']) {
        $hist = get_post_meta($id, '_swpa_invoice_history', true);
        $hist = is_array($hist) ? $hist : [];
        $hist[] = $reg['invoice'] + ['replaced' => wp_date('Y-m-d'), 'total' => $old_total ?? $reg['total']];
        update_post_meta($id, '_swpa_invoice_history', $hist);
        delete_post_meta($id, '_swpa_invoice');
    }
    return swpa_invoice_create($id);
}

/** FPDF uses Windows-1252. */
function swpa_pdf_txt(string $s): string {
    $s = str_replace(['€', '–', '„', '“', '’'], ['EUR', '-', '"', '"', "'"], $s);
    return (string) iconv('UTF-8', 'windows-1252//TRANSLIT', $s);
}

/** PDF content as string. Language follows the registration (DE/EN). */
function swpa_invoice_pdf(int $id): ?string {
    $reg = swpa_reg_get($id);
    $cfg = $reg ? swpa_event_cfg($reg['event']) : null;
    if (!$reg || !$cfg || !$reg['invoice']) {
        return null;
    }
    require_once SWPA_DIR . '/lib/fpdf.php';
    $l = $reg['lang'];
    $t = fn($de, $en) => swpa_pdf_txt(swpa_t($l, $de, $en));
    $x = fn($s) => swpa_pdf_txt((string) $s);
    $inv = $reg['invoice'];
    $is = array_replace(swpa_settings(), (array) ($inv['issuer'] ?? []));
    $d = $reg['data'];
    $money = fn($v) => $x(swpa_money((float) $v, $l));
    $date = $l === 'en' ? wp_date('j F Y', strtotime($inv['date'])) : wp_date('d.m.Y', strtotime($inv['date']));

    $pdf = new FPDF('P', 'mm', 'A4');
    $pdf->SetMargins(20, 20, 20);
    $pdf->SetAutoPageBreak(true, 30);
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', 'B', 14);
    $pdf->Cell(0, 7, $x($is['name']), 0, 1, 'R');
    $pdf->SetFont('Helvetica', '', 9);
    $pdf->Cell(0, 4.5, $x(trim($is['street'] . ', ' . $is['city'], ', ')), 0, 1, 'R');
    $pdf->Ln(14);
    $pdf->SetFont('Helvetica', '', 7);
    $pdf->Cell(0, 4, $x(trim("{$is['name']} · {$is['street']} · {$is['city']}", ' ·')), 0, 1);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->MultiCell(90, 5, $x("{$d['bill_name']}\n{$d['bill_street']}\n{$d['bill_zip']} {$d['bill_city']}\n{$d['bill_country']}"));
    $pdf->Ln(10);
    $pdf->SetFont('Helvetica', 'B', 13);
    $pdf->Cell(110, 7, $t('Rechnung', 'Invoice') . ' ' . $x($inv['number']));
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(0, 7, $t('Datum', 'Date') . ': ' . $x($date), 0, 1, 'R');
    $pdf->Ln(2);
    $pdf->MultiCell(0, 5, $t('Anmeldung', 'Registration') . ': ' . $x(swpa_t($l, $cfg['title_de'], $cfg['title_en']))
        . "\n" . $t('Teilnehmer/in', 'Participant') . ': ' . $x("{$d['first']} {$d['last']}, {$d['club']}"));
    $pdf->Ln(4);
    $pdf->SetFont('Helvetica', 'B', 10);
    $pdf->SetFillColor(230, 233, 237);
    $pdf->Cell(130, 7, $t('Leistung', 'Item'), 'B', 0, 'L', true);
    $pdf->Cell(0, 7, $t('Betrag', 'Amount'), 'B', 1, 'R', true);
    $pdf->SetFont('Helvetica', '', 10);
    foreach (swpa_reg_lines($cfg, $reg) as $ln) {
        $pdf->Cell(130, 6.5, $x($ln['label']), 'B');
        $pdf->Cell(0, 6.5, $ln['price'] === null ? $t('inkl.', 'incl.') : $money($ln['price']), 'B', 1, 'R');
    }
    $pdf->SetFont('Helvetica', 'B', 10);
    $pdf->Cell(130, 8, $t('Gesamtbetrag', 'Total'));
    $pdf->Cell(0, 8, $money($reg['total']), 0, 1, 'R');
    $pdf->SetFont('Helvetica', '', 9);
    if ($is['tax_note'] !== '') {
        $pdf->MultiCell(0, 4.5, $x($is['tax_note']));
    }
    $pdf->Ln(4);
    $pdf->SetFont('Helvetica', '', 10);
    if ($d['payment'] === 'cash') {
        $pdf->MultiCell(0, 5, $reg['paid'] ? $t('Betrag bar erhalten.', 'Amount received in cash.')
            : $t('Zahlung: bar vor Ort beim Check-in.', 'Payment: cash on site at check-in.'));
    } elseif ($reg['paid']) {
        $pdf->MultiCell(0, 5, $t('Betrag dankend erhalten.', 'Amount received, thank you.'));
    } else {
        $pdf->MultiCell(0, 5, $t("Bitte überweise den Betrag innerhalb von {$cfg['pay_days']} Tagen unter Angabe der Rechnungsnummer.",
            "Please transfer the amount within {$cfg['pay_days']} days, quoting the invoice number."));
    }
    // footer: bank and tax number
    $pdf->SetAutoPageBreak(false);
    $pdf->SetY(-40);
    $pdf->SetFont('Helvetica', '', 8);
    $pdf->SetDrawColor(180, 180, 180);
    $pdf->Cell(0, 0, '', 'T', 1);
    $pdf->Ln(2);
    $y = $pdf->GetY();
    $pdf->MultiCell(85, 4, $x("{$is['name']}\n{$is['street']}\n{$is['city']}"));
    $pdf->SetXY(105, $y);
    $pdf->MultiCell(85, 4, $x(trim("{$is['bank']}\n" . $t('Kontoinhaber', 'Account holder') . ": {$is['holder']}\nIBAN: {$is['iban']}  BIC: {$is['bic']}"
        . ($is['taxno'] !== '' ? "\n" . swpa_t($l, 'Steuernummer', 'Tax number') . ": {$is['taxno']}" : ''))));
    return $pdf->Output('S');
}

/** Write the PDF to a temp file (for mail attachments). Caller deletes it. */
function swpa_invoice_pdf_file(int $id): ?string {
    $pdf = swpa_invoice_pdf($id);
    $reg = swpa_reg_get($id);
    if ($pdf === null || !$reg) {
        return null;
    }
    $dir = trailingslashit(get_temp_dir()) . 'swpa-' . wp_generate_password(8, false);
    wp_mkdir_p($dir);
    $f = "$dir/" . swpa_t($reg['lang'], 'Rechnung', 'Invoice') . "-{$reg['invoice']['number']}.pdf";
    file_put_contents($f, $pdf);
    return $f;
}
