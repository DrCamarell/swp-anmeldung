<?php
/* Invoices: gap-free number per year (PREFIX2027-0001), PDF generated on demand with FPDF (nothing stored as file). */

defined('ABSPATH') || exit;

/** Year an event belongs to (last day, else registration close/open, else today). */
function swpa_event_year(?array $cfg): string {
    foreach (['end', 'close', 'open'] as $k) {
        if (!empty($cfg[$k]) && preg_match('/^(\d{4})-/', (string) $cfg[$k], $m)) {
            return $m[1];
        }
    }
    return wp_date('Y');
}

/**
 * Number series of an event: with an event abbreviation PREFIX-ABBRYEAR-001 (counted per abbreviation and event year),
 * without one the old yearly series PREFIX2027-0001. Returns [series key, format with %d].
 */
function swpa_invoice_series(?array $cfg): array {
    $prefix = swpa_settings()['prefix'];
    $abbr = (string) ($cfg['abbr'] ?? '');
    if ($abbr !== '') {
        $key = $abbr . swpa_event_year($cfg);
        return [$key, "$prefix-$key-%03d"];
    }
    $year = wp_date('Y');
    return [$year, "$prefix$year-%04d"];
}

/** Example number for previews (counter shown as XXX). */
function swpa_invoice_number_example(?array $cfg): string {
    [, $fmt] = swpa_invoice_series($cfg);
    return preg_replace('/%0(\d)d/', 'XXX', $fmt);
}

function swpa_invoice_next_number(?array $cfg = null, bool $test = false): string {
    swpa_lock('invoice');
    [$key, $fmt] = swpa_invoice_series($cfg);
    if ($test) {
        // test runs count separately and never use up a real number
        $key = 'TEST-' . $key;
        $fmt = 'TEST-' . $fmt;
    }
    $seq = get_option('swpa_invoice_seq', []);
    $seq = is_array($seq) ? $seq : [];
    $n = (int) ($seq[$key] ?? 0) + 1;
    $seq[$key] = $n;
    update_option('swpa_invoice_seq', $seq, false);
    swpa_unlock('invoice');
    return sprintf($fmt, $n);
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
    $inv = ['number' => swpa_invoice_next_number(swpa_event_cfg($reg['event']), $reg['test']), 'date' => wp_date('Y-m-d'), 'issuer' => swpa_settings()];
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

/** FPDF uses Windows-1252 (contains €, „“, –). */
function swpa_pdf_txt(string $s): string {
    return (string) iconv('UTF-8', 'windows-1252//TRANSLIT', $s);
}

/** PDF content as string. Language follows the registration (DE/EN). */
function swpa_invoice_pdf(int $id, bool $confirmation = false): ?string {
    $reg = swpa_reg_get($id);
    $cfg = $reg ? swpa_event_cfg($reg['event']) : null;
    if (!$reg || !$cfg || !$reg['invoice']) {
        return null;
    }
    $l = $reg['lang'];
    $inv = $reg['invoice'];
    $d = $reg['data'];
    return swpa_invoice_render([
        'lang' => $l, 'issuer' => array_replace(swpa_settings(), (array) ($inv['issuer'] ?? [])),
        'number' => $inv['number'], 'date' => $inv['date'],
        'address' => array_values(array_filter([$d['bill_name'] ?? '', $d['bill_street'] ?? '',
            trim(($d['bill_zip'] ?? '') . ' ' . ($d['bill_city'] ?? '')), $d['bill_country'] ?? ''], fn($v) => trim($v) !== '')),
        'event' => swpa_t($l, $cfg['title_de'], $cfg['title_en']),
        'participant' => trim("{$d['first']} {$d['last']}") . (($d['club'] ?? '') !== '' ? ", {$d['club']}" : ''),
        'lines' => swpa_reg_lines($cfg, $reg), 'total' => (float) $reg['total'],
        'payment' => $d['payment'] ?? 'transfer', 'paid' => $reg['paid'], 'pay_days' => (int) ($cfg['pay_days'] ?? 14),
        'reference' => trim($inv['number'] . ' ' . ($d['last'] ?? '')),
        'test' => $reg['test'],
        'confirmation' => $confirmation ? swpa_confirmation_facts($cfg, $reg) : null,
        'girocode' => swpa_girocode_for_reg($reg),
    ]);
}

/** Data of the registration confirmation page that is put in front of the invoice (mail attachment). */
function swpa_confirmation_facts(array $cfg, array $reg): array {
    $l = $reg['lang'];
    $d = $reg['data'];
    $t = fn($de, $en) => swpa_t($l, $de, $en);
    $ts = strtotime((string) ($reg['created'] ?? '')) ?: time();
    $facts = [
        [$t('Name', 'Name'), trim("{$d['first']} {$d['last']}")],
        [$t('Verein', 'Club'), (string) ($d['club'] ?? '')],
        [$t('E-Mail', 'E-mail'), (string) ($d['email'] ?? '')],
        [$t('Angemeldet am', 'Registered on'), $l === 'en' ? wp_date('j F Y, g:i a', $ts) : wp_date('d.m.Y, H:i \\U\\h\\r', $ts)],
        [$t('Zahlungsart', 'Payment'), swpa_t($l, ...SWPA_PAYMENTS[$d['payment'] ?? 'transfer'])],
        [$t('Rechnungsnummer', 'Invoice no.'), (string) ($reg['invoice']['number'] ?? '')],
    ];
    if ($reg['total'] <= 0) {
        $note = $t('Es ist nichts zu bezahlen. Die Rechnung findest du auf der nächsten Seite.', 'Nothing is due. The invoice is on the next page.');
    } elseif (($d['payment'] ?? '') === 'cash') {
        $note = $t('Du bezahlst bar vor Ort beim Check-in. Die Rechnung findest du auf der nächsten Seite.', 'You pay in cash on site at check-in. The invoice is on the next page.');
    } else {
        $note = $t("Bitte überweise den Betrag innerhalb von {$cfg['pay_days']} Tagen. Rechnung und Bankverbindung findest du auf der nächsten Seite.",
                   "Please transfer the amount within {$cfg['pay_days']} days. Invoice and bank details are on the next page.");
    }
    $note .= "\n\n" . $t('Bitte bewahre dieses Dokument auf. Wenn sich etwas ändert oder du absagen musst, antworte einfach auf unsere E-Mail.',
                         'Please keep this document. If anything changes or you need to cancel, just reply to our e-mail.');
    return ['first' => (string) $d['first'], 'facts' => array_values(array_filter($facts, fn($f) => $f[1] !== '')), 'note' => $note];
}

/** Sample invoice with the current settings (settings page preview). */
function swpa_invoice_sample_pdf(): string {
    $n = swpa_invoice_number_example(['abbr' => 'TDS', 'end' => wp_date('Y') . '-01-01']);
    $s = swpa_settings();
    return swpa_invoice_render([
        'girocode' => $s['girocode'] !== '0' ? swpa_girocode_build((string) $s['holder'], (string) $s['iban'], (string) $s['bic'], 6750, "$n Musterfrau") : null,
        'lang' => 'de', 'issuer' => swpa_settings(), 'number' => $n, 'date' => wp_date('Y-m-d'),
        'address' => ['Erika Musterfrau', 'Musterstraße 1', '12345 Musterstadt', 'Deutschland'],
        'event' => 'Beispiel-Event', 'participant' => 'Erika Musterfrau, Musterverein',
        'lines' => [['label' => '2 Tage: Samstag, Sonntag (Turnier und/oder Workshop)', 'price' => 60.0],
                    ['label' => 'Seitschwert Offen (Sonntag)', 'price' => null],
                    ['label' => 'Mittagsbuffet Samstag', 'price' => 15.0],
                    ['label' => 'Rabatt (BEISPIEL)', 'price' => -7.5]],
        'total' => 67.5, 'payment' => 'transfer', 'paid' => false, 'pay_days' => 14, 'reference' => "$n Musterfrau",
    ]);
}

/** Draw the invoice in the letterhead layout. $c: see swpa_invoice_pdf(). */
function swpa_invoice_render(array $c): string {
    require_once SWPA_DIR . '/lib/fpdf.php';
    require_once SWPA_DIR . '/includes/pdf.php';
    $l = $c['lang'];
    $t = fn($de, $en) => swpa_pdf_txt(swpa_t($l, $de, $en));
    $x = fn($s) => swpa_pdf_txt((string) $s);
    $is = $c['issuer'];
    $money = fn($v) => $x(swpa_money((float) $v, $l));
    $ts = strtotime($c['date']);
    $date = $l === 'en' ? wp_date('j F Y', $ts) : wp_date('d.m.Y', $ts);
    $place = trim((string) preg_replace('/^[A-Z]{0,2}-?\d{4,5}\s*/', '', (string) $is['city']));
    $F = 'Times';
    $gray = [90, 90, 90];
    $L = 20;          // left margin
    $W = 170;         // text width

    $pdf = new SWPA_PDF('P', 'mm', 'A4');
    $pdf->SetTitle($x(swpa_t($l, 'Rechnung', 'Invoice') . ' ' . $c['number']), false);
    $pdf->SetAuthor($x($is['name']), false);
    $pdf->bg = swpa_settings_image($is, 'img_background');
    $footer = swpa_invoice_footer_cols($is, $l);
    $strip = swpa_settings_image($is, 'img_footer');
    $stripH = 0;
    if ($strip !== '' && ($sz = @getimagesize($strip)) && $sz[0] > 0) {
        $stripH = min(14, $W * $sz[1] / $sz[0]);
    }
    // footer height: columns (label + up to 6 lines), register line, logo strip
    $rows = max(array_map(fn($col) => count($col['lines']), $footer ?: [['lines' => []]]));
    $footH = 4 + $rows * 3 + ($is['footer_line'] !== '' ? 4 : 0) + ($stripH ? $stripH + 2 : 0) + 6;
    $pdf->footerFn = function (FPDF $p) use ($footer, $is, $strip, $stripH, $footH, $x, $F, $gray, $L, $W) {
        $y0 = 297 - $footH;
        $n = count($footer);
        // column widths from their content; shrink the font if all columns do not fit next to each other
        $size = 7;
        $widths = [];
        foreach ($footer as $i => $col) {
            $p->SetFont($F, 'B', $size + 0.5);
            $w = $p->GetStringWidth($x($col['title']));
            $p->SetFont($F, 'I', $size);
            foreach ($col['lines'] as $ln) {
                $w = max($w, $p->GetStringWidth($x($ln)));
            }
            $widths[$i] = $w + 0.5;
        }
        $minGap = 3;
        $need = array_sum($widths) + $minGap * max(0, $n - 1);
        if ($need > $W) {
            $f = ($W - $minGap * max(0, $n - 1)) / array_sum($widths);
            $size *= $f;
            $widths = array_map(fn($w) => $w * $f, $widths);
        }
        $gap = $n > 1 ? ($W - array_sum($widths)) / ($n - 1) : 0;
        $p->SetTextColor(...$gray);
        $cx = $L;
        foreach ($footer as $i => $col) {
            $p->SetXY($cx, $y0);
            $p->SetFont($F, 'B', $size + 0.5);
            $p->Cell($widths[$i], 3.5, $x($col['title']), 0, 2);
            foreach ($col['lines'] as $j => $ln) {
                $p->SetFont($F, $j === 0 && !empty($col['name']) ? '' : 'I', $size);
                $p->Cell($widths[$i], 3, $x($ln), 0, 2);
            }
            $cx += $widths[$i] + $gap;
        }
        $y = $y0 + 4 + max(array_map(fn($col) => count($col['lines']), $footer ?: [['lines' => []]])) * 3 + 1;
        if ($is['footer_line'] !== '') {
            $p->SetXY($L, $y);
            $p->SetFont($F, '', 7);
            $p->Cell($W, 3.5, $x($is['footer_line']), 0, 1, 'C');
            $y += 4.5;
        }
        if ($strip !== '') {
            $p->Image($strip, $L, $y, $W, $stripH);
        }
        $p->SetTextColor(0);
    };
    $pdf->SetMargins($L, 20, 210 - $L - $W);
    $pdf->SetAutoPageBreak(true, $footH + 5);
    // letterhead + address window + date: drawn on the first page of every part (confirmation, invoice)
    $head = function () use ($pdf, $L, $W, $is, $x, $F, $gray, $c, $date, $place) {
    // letterhead: lettering/name and lines right-aligned, logos to the right of it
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

    // sender line and address window
    $pdf->SetY(max($pdf->GetY() + 8, 45));
    $pdf->SetFont($F, 'U', 7);
    $pdf->SetTextColor(...$gray);
    $pdf->Cell(90, 4, $x(implode(' · ', array_filter([$is['name'], $is['street'], $is['city']]))), 0, 1);
    $pdf->SetTextColor(0);
    $pdf->SetFont($F, '', 11);
    foreach ($c['address'] as $ln) {
        $pdf->Cell(90, 5, $x($ln), 0, 1);
    }
    $pdf->Ln(6);
    $pdf->Cell(0, 5, $x(($place !== '' ? "$place, " : '') . $date), 0, 1, 'R');
    $pdf->Ln(6);
    };
    $pdf->AddPage();
    $head();

    // confirmation of registration first (if given), the invoice follows on its own page
    if (!empty($c['confirmation'])) {
        $cf = $c['confirmation'];
        $pdf->SetFont($F, 'B', 13);
        $pdf->Cell(0, 7, (!empty($c['test']) ? $t('TESTLAUF ', 'TEST RUN ') : '') . $t('Anmeldebestätigung', 'Registration confirmation'), 0, 1);
        $pdf->Ln(2);
        $pdf->SetFont($F, '', 11);
        $pdf->MultiCell(0, 5, $t('Hallo ', 'Hello ') . $x($cf['first']) . ',');
        $pdf->Ln(1);
        $pdf->MultiCell(0, 5, $t("vielen Dank, deine Anmeldung zu „{$c['event']}“ ist bei uns eingegangen.", "thank you, your registration for “{$c['event']}” has been received."));
        $pdf->Ln(3);
        foreach ($cf['facts'] as [$k, $v]) {
            $pdf->SetFont($F, 'B', 10.5);
            $pdf->Cell(42, 5.5, $x($k), 0, 0);
            $pdf->SetFont($F, '', 10.5);
            $pdf->MultiCell(0, 5.5, $x($v));
        }
        $pdf->Ln(3);
        $pdf->SetFont($F, 'B', 11);
        $pdf->Cell(0, 6, $t('Deine Buchung', 'Your booking'), 0, 1);
        $pdf->SetFont($F, '', 10.5);
        foreach ($c['lines'] as $ln) {
            $pdf->Cell(130, 5.5, $x('• ' . $ln['label']), 0, 0);
            $pdf->Cell(40, 5.5, $ln['price'] === null ? $t('inkl.', 'incl.') : $money($ln['price']), 0, 1, 'R');
        }
        $pdf->SetFont($F, 'B', 10.5);
        $pdf->Cell(130, 6.5, $t('Gesamtsumme', 'Total'), 'T', 0);
        $pdf->Cell(40, 6.5, $money($c['total']), 'T', 1, 'R');
        $pdf->Ln(4);
        $pdf->SetFont($F, '', 10.5);
        $pdf->MultiCell(0, 5, $x($cf['note']));
        $pdf->AddPage();
        $head();
    }

    // title and text
    if (!empty($c['test'])) {
        $pdf->SetTextColor(200, 0, 0);
        $pdf->SetFont($F, 'B', 16);
        $pdf->Cell(0, 8, $t('TESTLAUF – keine gültige Rechnung, bitte nicht bezahlen', 'TEST RUN – not a valid invoice, please do not pay'), 0, 1);
        $pdf->SetTextColor(0);
    }
    $pdf->SetFont($F, 'B', 13);
    $pdf->Cell(0, 7, (!empty($c['test']) ? $t('TESTLAUF ', 'TEST RUN ') : '') . $t('Rechnung Nr. ', 'Invoice no. ') . $x($c['number']), 0, 1);
    $pdf->Ln(2);
    $pdf->SetFont($F, '', 11);
    $pdf->MultiCell(0, 5, $t('Sehr geehrte Damen und Herren,', 'Dear Sir or Madam,'));
    $pdf->Ln(1);
    $pdf->MultiCell(0, 5, $t("für die Anmeldung zur Veranstaltung „{$c['event']}“ stellen wir Ihnen folgende Posten in Rechnung:",
                             "for the registration for the event “{$c['event']}” we invoice the following items:"));
    $pdf->SetFont($F, 'I', 10);
    $pdf->MultiCell(0, 5, $t('Teilnehmer*in', 'Participant') . ': ' . $x($c['participant']));
    $pdf->Ln(3);

    // items table
    $cw = [12, 98, 15, 22.5, 22.5];
    $pdf->SetDrawColor(60, 60, 60);
    $pdf->SetFillColor(217, 217, 217);
    $pdf->SetFont($F, '', 10.5);
    foreach ([$t('Pos.', 'No.'), $t('Bezeichnung', 'Description'), $t('Menge', 'Qty'), $t('Einzelpreis', 'Unit price'), $t('Gesamtpreis', 'Amount')] as $i => $h) {
        $pdf->Cell($cw[$i], 6.5, $h, 1, 0, $i >= 2 ? ($i === 2 ? 'C' : 'R') : 'L', true);
    }
    $pdf->Ln();
    foreach (array_values($c['lines']) as $i => $ln) {
        $price = $ln['price'] === null ? $t('inkl.', 'incl.') : $money($ln['price']);
        $label = $x($ln['label']);
        $lines = max(1, (int) ceil($pdf->GetStringWidth($label) / ($cw[1] - 2)));
        $h = 6 * $lines;
        if ($pdf->GetY() + $h > 297 - $footH - 5) {
            $pdf->AddPage();
        }
        $y = $pdf->GetY();
        $pdf->Cell($cw[0], $h, (string) ($i + 1), 1);
        $xx = $pdf->GetX();
        $pdf->MultiCell($cw[1], 6, $label, 1, 'L');
        $pdf->SetXY($xx + $cw[1], $y);
        $pdf->Cell($cw[2], $h, '1', 1, 0, 'C');
        $pdf->Cell($cw[3], $h, $price, 1, 0, 'R');
        $pdf->Cell($cw[4], $h, $price, 1, 1, 'R');
    }
    $pdf->SetFont($F, 'B', 10.5);
    $pdf->Cell($cw[0] + $cw[1] + $cw[2] + $cw[3], 7, $t('Gesamtsumme:', 'Total:'), 1, 0, 'R', true);
    $pdf->Cell($cw[4], 7, $money($c['total']), 1, 1, 'R', true);
    if (trim((string) $is['tax_note']) !== '') {
        $pdf->SetFont($F, 'I', 8.5);
        $pdf->Ln(1);
        $pdf->MultiCell(0, 4, $x($is['tax_note']));
    }
    $pdf->Ln(5);

    // payment
    $pdf->SetFont($F, '', 11);
    $amount = swpa_money((float) $c['total'], $l);   // raw UTF-8, converted together with the sentence
    if ($c['total'] <= 0) {
        $pdf->MultiCell(0, 5, $t('Es ist nichts zu bezahlen.', 'Nothing is due.'));
    } elseif ($c['payment'] === 'cash') {
        $pdf->MultiCell(0, 5, $c['paid'] ? $t("Den Betrag von $amount haben wir bar erhalten.", "We have received the amount of $amount in cash.")
            : $t("Bitte bezahlen Sie den Betrag von $amount bar vor Ort beim Check-in.", "Please pay the amount of $amount in cash on site at check-in."));
    } elseif ($c['paid']) {
        $pdf->MultiCell(0, 5, $t("Den Betrag von $amount haben wir dankend erhalten.", "We have received the amount of $amount, thank you."));
    } else {
        $pdf->MultiCell(0, 5, $t("Bitte überweisen Sie den Betrag von $amount innerhalb von {$c['pay_days']} Tagen unter Angabe von „{$c['reference']}“ auf das unten stehende Konto.",
            "Please transfer the amount of $amount within {$c['pay_days']} days to the account below, quoting “{$c['reference']}”."));
        if (!empty($c['girocode'])) {
            // GiroCode (EPC QR) with a short note; on the next page if it does not fit above the footer
            $side = 30;
            $pdf->Ln(4);
            if ($pdf->GetY() + $side > 297 - $footH - 5) {
                $pdf->AddPage();
            }
            $y = $pdf->GetY();
            swpa_girocode_pdf($pdf, $c['girocode']['qr'], $L, $y, $side);
            $pdf->SetXY($L + $side + 4, $y + 7);
            $pdf->SetFont($F, 'B', 10.5);
            $pdf->Cell($W - $side - 4, 5, $x(swpa_girocode_title($l)), 0, 2);
            $pdf->SetFont($F, '', 9.5);
            $pdf->MultiCell($W - $side - 4, 4.5, $x(swpa_girocode_hint($l)));
            $pdf->SetFont($F, '', 11);
            $pdf->SetY($y + $side - 4);
        }
    }
    $pdf->Ln(8);
    $pdf->MultiCell(0, 5, $t('Mit freundlichen Grüßen', 'Kind regards'));
    $pdf->Ln(6);
    $signer = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $is['signer'])), fn($v) => $v !== ''));
    foreach ($signer ?: [$is['name']] as $i => $ln) {
        $pdf->SetFont($F, $i === 0 ? '' : 'I', $i === 0 ? 11 : 10);
        $pdf->Cell(0, 5, $x($ln), 0, 1);
    }
    return $pdf->Output('S');
}

/**
 * Footer columns: postal address, the columns from the settings, bank details.
 * Returns [['title', 'lines' => [], 'name' => bool]].
 */
function swpa_invoice_footer_cols(array $is, string $l): array {
    $cols = [['title' => swpa_t($l, 'Postanschrift:', 'Postal address:'), 'name' => true,
              'lines' => array_values(array_filter([$is['name'], $is['street'], $is['city'], $is['email']]))]];
    $extra = trim((string) $is['footer_cols']);
    if ($extra !== '') {
        foreach (preg_split('/^\s*--\s*$/m', $extra) as $block) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', trim($block))), fn($v) => $v !== ''));
            if ($lines) {
                $cols[] = ['title' => array_shift($lines), 'lines' => $lines, 'name' => false];
            }
        }
    }
    $bank = array_values(array_filter([$is['bank'], $is['iban'] !== '' ? 'IBAN: ' . $is['iban'] : '', $is['bic'] !== '' ? 'BIC: ' . $is['bic'] : '',
        $is['holder'] !== '' && $is['holder'] !== $is['name'] ? swpa_t($l, 'Kontoinhaber: ', 'Account holder: ') . $is['holder'] : '',
        $is['taxno'] !== '' ? swpa_t($l, 'Steuernr.: ', 'Tax no.: ') . $is['taxno'] : '']));
    if ($bank) {
        $cols[] = ['title' => swpa_t($l, 'Bankverbindung:', 'Bank details:'), 'lines' => $bank, 'name' => false];
    }
    return $cols;
}

/** Write the PDF to a temp file (for mail attachments). Caller deletes it. */
function swpa_invoice_pdf_file(int $id, bool $confirmation = false): ?string {
    $pdf = swpa_invoice_pdf($id, $confirmation);
    $reg = swpa_reg_get($id);
    if ($pdf === null || !$reg) {
        return null;
    }
    $dir = trailingslashit(get_temp_dir()) . 'swpa-' . wp_generate_password(8, false);
    wp_mkdir_p($dir);
    $f = "$dir/" . ($confirmation ? swpa_t($reg['lang'], 'Anmeldebestaetigung-und-Rechnung', 'Registration-confirmation-and-invoice') : swpa_t($reg['lang'], 'Rechnung', 'Invoice'))
        . "-{$reg['invoice']['number']}.pdf";
    file_put_contents($f, $pdf);
    return $f;
}
