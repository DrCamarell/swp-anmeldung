<?php
/* Gift ticket confirmation (PDF) for the gifted person: no price, no invoice number, no bank details.
   Two designs: 'urkunde' (gift certificate) and 'brief' (letterhead). One page; if the content is too long the text gets
   smaller first and only then continues on a second page. */

defined('ABSPATH') || exit;

const SWPA_GIFT_MONTHS = [
    'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
    'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
];

/** Short names of the known consents (the full texts would not fit). */
const SWPA_GIFT_CONSENT_SHORT = [
    'ddhfhr'   => ['Weitergabe an DDHF und HEMA Ratings', 'Transfer to the DDHF and HEMA Ratings'],
    'hranon'   => ['Anonymisierung bei HEMA Ratings gewünscht', 'Anonymisation on HEMA Ratings requested'],
    'liga'     => ['Weitergabe an die TdS-Liga', 'Transfer to the TdS league'],
    'ligaanon' => ['Anonym in der Rangliste der TdS-Liga', 'Anonymous in the TdS league ranking'],
    'haftung'  => ['Haftung und Teilnahme auf eigene Gefahr', 'Liability and participation at your own risk'],
    'coc'      => ['Code of Conduct', 'Code of conduct'],
    'storno'   => ['Stornobedingungen', 'Cancellation terms'],
    'privacy'  => ['Datenverwendung und Infos per E-Mail', 'Use of data and updates by e-mail'],
];

/** Event date from the last day and the number of days ("6. und 7. Februar 2027"), '' without a last day. */
function swpa_gift_dates(array $cfg, string $lang): string {
    $end = date_create_immutable((string) ($cfg['end'] ?? ''), new DateTimeZone('UTC'));
    if (empty($cfg['end']) || !$end) {
        return '';
    }
    $n = max(1, count($cfg['days'] ?? []));
    $start = $end->modify('-' . ($n - 1) . ' days');
    $m = SWPA_GIFT_MONTHS[swpa_lang($lang)];
    $fmt = fn($d, bool $month = true, bool $year = true) => $d->format('j') . ($lang === 'en' ? '' : '.')
        . ($month ? ' ' . $m[(int) $d->format('n') - 1] : '') . ($year ? ' ' . $d->format('Y') : '');
    if ($n === 1) {
        return $fmt($end);
    }
    $sameYear = $start->format('Y') === $end->format('Y');
    $from = $fmt($start, $start->format('Y-m') !== $end->format('Y-m'), !$sameYear);
    return $from . ($n === 2 ? swpa_t($lang, ' und ', ' and ') : swpa_t($lang, ' bis ', ' to ')) . $fmt($end);
}

/** What the ticket includes, as [heading, text] rows: per day the booked items, then shirts. Own list without any amounts. */
function swpa_gift_positions(array $cfg, array $reg): array {
    $l = $reg['lang'];
    $items = (array) ($reg['data']['items'] ?? []);
    $rows = [];
    $days = $cfg['days'] ?? [];
    $days[] = ['key' => '', 'de' => 'Außerdem', 'en' => 'Also'];
    foreach ($days as $day) {
        $names = [];
        foreach ($cfg['items'] as $it) {
            if ($it['day'] === $day['key'] && in_array($it['key'], $items, true)) {
                $names[] = swpa_t($l, $it['de'], $it['en']);
            }
        }
        if ($names) {
            $rows[] = [swpa_t($l, $day['de'], $day['en']), implode(', ', $names)];
        }
    }
    foreach (array_values((array) ($reg['data']['shirts'] ?? [])) as $i => $sh) {
        $rows[] = [$i === 0 ? 'Shirt' : '', swpa_shirt_label($cfg, (array) $sh, $l)];
    }
    return $rows;
}

/** Short list of the consents that were given for the gifted person, photo/video always with yes or no. */
function swpa_gift_consent_list(array $cfg, array $reg): array {
    $l = $reg['lang'];
    $d = $reg['data'];
    $out = [];
    $photo = [];
    foreach ($cfg['consents'] ?? [] as $c) {
        if (!swpa_consent_relevant($cfg, $c, (array) ($d['items'] ?? []))) {
            continue;
        }
        $yes = ($d['consents'][$c['key']] ?? '') === 'yes';
        if (swpa_consent_is_photo($c)) {
            $photo[] = swpa_t($l, 'Foto/Video: ', 'Photo/video: ') . ($yes ? swpa_t($l, 'ja', 'yes') : swpa_t($l, 'nein', 'no'));
        } elseif ($yes) {
            if (isset(SWPA_GIFT_CONSENT_SHORT[$c['key']])) {
                $out[] = swpa_t($l, ...SWPA_GIFT_CONSENT_SHORT[$c['key']]);
            } else {
                $text = trim((string) preg_replace('/^\s*optional\s*:\s*/iu', '', swpa_t($l, $c['de'], $c['en'])));
                $head = trim((string) strtok($text, ':'));
                $out[] = mb_strimwidth($head !== $text && mb_strlen($head) <= 60 ? $head : $text, 0, 60, '…');
            }
        }
    }
    return array_merge($out, $photo);
}

/** Documents to read: privacy notice and code of conduct as [label, url]. */
function swpa_gift_links(array $cfg, string $lang): array {
    $url = function (string $key) use ($cfg, $lang): string {
        foreach ($cfg['consents'] ?? [] as $c) {
            if ($c['key'] === $key) {
                return (string) ($lang === 'en' && !empty($c['url_en']) ? $c['url_en'] : ($c['url'] ?? ''));
            }
        }
        return '';
    };
    $out = [];
    $privacy = (string) ($cfg['privacy_url'] ?? '') ?: $url('privacy');
    if ($privacy !== '') {
        $out[] = [swpa_t($lang, 'Datenschutzhinweise', 'Privacy notice'), $privacy];
    }
    if ($url('coc') !== '') {
        $out[] = [swpa_t($lang, 'Verhaltenskodex', 'Code of conduct'), $url('coc')];
    }
    return $out;
}

/** Ticket confirmation of a gift as PDF string, null if the registration is no gift. */
function swpa_gift_pdf(int $id): ?string {
    $reg = swpa_reg_get($id);
    $cfg = $reg ? swpa_event_cfg($reg['event']) : null;
    $g = $reg ? swpa_gift($reg) : null;
    if (!$reg || !$cfg || !$g) {
        return null;
    }
    $l = $reg['lang'];
    return swpa_gift_pdf_render([
        'lang' => $l, 'issuer' => swpa_settings(), 'design' => isset(SWPA_GIFT_DESIGNS[$g['design'] ?? '']) ? $g['design'] : array_key_first(SWPA_GIFT_DESIGNS),
        'event' => swpa_t($l, $cfg['title_de'], $cfg['title_en']), 'dates' => swpa_gift_dates($cfg, $l),
        'name' => swpa_gift_recipient($reg), 'from' => (string) ($g['from'] ?? ''), 'msg' => (string) ($g['msg'] ?? ''),
        'rows' => swpa_gift_positions($cfg, $reg), 'hint' => swpa_gift_hint($cfg, $reg),
        'consents' => swpa_gift_consent_list($cfg, $reg), 'links' => swpa_gift_links($cfg, $l),
        'test' => $reg['test'], 'cancelled' => $reg['status'] === 'cancelled',
    ]);
}

/** Text for FPDF: emoji and pictographs have no place in Windows-1252 and are left out. */
function swpa_gift_pdf_str(string $s): string {
    return swpa_pdf_txt((string) preg_replace('/[\x{2190}-\x{2BFF}\x{FE00}-\x{FE0F}\x{200D}\x{1F000}-\x{1FFFF}\x{E0000}-\x{E007F}]+/u', '', $s));
}

/** Is the tournament lettering (Algerian, as on the event shirt) to be used for this title? It only has basic
    capitals and digits, and the font files are only part of the release ZIP, not of the repository. */
function swpa_gift_pdf_lettered(string $title): bool {
    return stripos($title, 'Torneo di Spada') !== false && !preg_match('/[^A-Za-z0-9 .\'-]/', $title)
        && is_readable(SWPA_DIR . '/assets/fonts/algerian.php') && is_readable(SWPA_DIR . '/assets/fonts/algerian.z');
}

/** Height that a drawing function needs (drawn on a throw-away copy). */
function swpa_gift_pdf_height(SWPA_PDF $pdf, callable $draw): float {
    $m = clone $pdf;
    $m->SetAutoPageBreak(false);
    $m->SetY(0);
    $draw($m);
    return $m->GetY();
}

/** See swpa_gift_pdf() for $c. Tries smaller font sizes until everything fits on one page. */
function swpa_gift_pdf_render(array $c): string {
    require_once SWPA_DIR . '/lib/fpdf.php';
    require_once SWPA_DIR . '/includes/pdf.php';
    $scales = [1.0, 0.93, 0.86, 0.8, 0.74];
    foreach ($scales as $i => $k) {
        $pdf = swpa_gift_pdf_draw($c, $k, $i === count($scales) - 1);
        if ($pdf) {
            break;
        }
    }
    return $pdf->Output('S');
}

/** Draw at font scale $k. Returns null if it needs a second page and $anyway is false. */
function swpa_gift_pdf_draw(array $c, float $k, bool $anyway): ?SWPA_PDF {
    $l = $c['lang'];
    $is = $c['issuer'];
    $cert = $c['design'] === 'urkunde';
    $t = fn($de, $en) => swpa_t($l, $de, $en);
    $x = fn($s) => swpa_gift_pdf_str((string) $s);
    $F = 'Times';
    $blue = [31, 45, 92];
    $gold = [168, 132, 44];
    $gray = [90, 90, 90];
    $L = 20;
    $W = 170;
    $align = $cert ? 'C' : 'L';

    $pdf = new SWPA_PDF('P', 'mm', 'A4');
    $pdf->SetTitle($x($t('Dein Ticket', 'Your ticket') . ' – ' . $c['event']), false);
    $pdf->SetAuthor($x($is['name']), false);
    $pdf->bg = swpa_settings_image($is, 'img_background');

    // footer: club line and logo strip (the certificate also gets its frame here)
    $strip = swpa_settings_image($is, 'img_footer');
    $stripW = $cert ? 160 : 170;
    $stripH = 0;
    if ($strip !== '' && ($sz = @getimagesize($strip)) && $sz[0] > 0) {
        $stripH = min(13, $stripW * $sz[1] / $sz[0]);
    }
    $bottom = $cert ? 12 : 6;                       // space below the logo strip
    $footH = $bottom + ($stripH ? $stripH + 2 : 0) + 7;
    $foot = implode(' · ', array_filter([$is['name'], $is['email'] !== '' ? $is['email'] : $is['from_email']]));
    $pdf->footerFn = function (FPDF $p) use ($cert, $blue, $gold, $gray, $strip, $stripW, $stripH, $bottom, $footH, $foot, $x, $F) {
        if ($cert) {
            $p->SetDrawColor(...$blue);
            $p->SetLineWidth(1.4);
            $p->Rect(7.7, 7.7, 194.6, 281.6);
            $p->SetDrawColor(...$gold);
            $p->SetLineWidth(0.4);
            $p->Rect(10.2, 10.2, 189.6, 276.6);
            $p->SetLineWidth(0.2);
            $p->SetDrawColor(0);
        }
        $p->SetTextColor(...$gray);
        $p->SetFont($F, '', 8);
        $p->SetXY(20, 297 - $footH);
        $p->Cell(170, 4, $x($foot), 0, 0, 'C');
        if ($strip !== '') {
            $p->Image($strip, (210 - $stripW) / 2, 297 - $bottom - $stripH, $stripW, $stripH);
        }
        $p->SetTextColor(0);
    };
    $pdf->SetMargins($L, 22, 210 - $L - $W);
    $pdf->SetAutoPageBreak(true, $footH + 2);
    if ($cert && swpa_gift_pdf_lettered($c['event'])) {
        $pdf->AddFont('Algerian', '', 'algerian.php', SWPA_DIR . '/assets/fonts');
    }
    $pdf->AddPage();
    $limit = 297 - $footH - 2;

    // head
    if ($cert) {
        $y = 16;
        $logo = swpa_settings_image($is, 'img_logo1') ?: swpa_settings_image($is, 'img_logo2');
        if ($logo !== '' && ($sz = @getimagesize($logo)) && $sz[1] > 0) {
            $h = 28 * $k;
            $w = min(60, $h * $sz[0] / $sz[1]);
            $h = $w * $sz[1] / $sz[0];
            $pdf->Image($logo, (210 - $w) / 2, $y, $w, $h);
            $y += $h + 4 * $k;
        } else {
            $y = 24;
        }
        $lettering = swpa_settings_image($is, 'img_lettering');
        if ($lettering !== '' && ($sz = @getimagesize($lettering)) && $sz[0] > 0) {
            $w = 100 * $k;
            $h = min(14, $w * $sz[1] / $sz[0]);
            $w = $h * $sz[0] / $sz[1];
            $pdf->Image($lettering, (210 - $w) / 2, $y, $w, $h);
            $y += $h;
        } else {
            $pdf->SetXY($L, $y);
            $pdf->SetFont($F, 'B', 18 * $k);
            $pdf->MultiCell($W, 8 * $k, $x($is['name']), 0, 'C');
            $y = $pdf->GetY();
        }
        $pdf->SetY($y + 7 * $k);
    } else {
        swpa_pdf_letterhead($pdf, $is, $L, $W);
        $pdf->SetY(max($pdf->GetY() + 10 * $k, 46));
    }

    // main part: event, gifted person, what the ticket includes
    $main = function (SWPA_PDF $pdf) use ($c, $k, $t, $x, $F, $cert, $align, $blue, $gold, $gray, $L, $W, $limit) {
        if (!empty($c['test']) || !empty($c['cancelled'])) {
            $pdf->SetTextColor(200, 0, 0);
            $pdf->SetFont($F, 'B', 15 * $k);
            $pdf->MultiCell($W, 7 * $k, $x(!empty($c['cancelled']) ? $t('STORNIERT – dieses Ticket ist nicht gültig', 'CANCELLED – this ticket is not valid')
                                                                  : $t('TESTLAUF – dieses Ticket ist nicht gültig', 'TEST RUN – this ticket is not valid')), 0, $align);
            $pdf->SetTextColor(0);
        }
        if ($cert) {
            $pdf->SetTextColor(...$blue);
        }
        if ($cert && swpa_gift_pdf_lettered($c['event'])) {
            $pdf->SetFont($F, 'B', 16 * $k);
            $pdf->MultiCell($W, 7 * $k, $x($t('Dein Ticket für', 'Your ticket for')), 0, 'C');
            $pdf->Ln(1.5 * $k);
            $pt = 32 * $k;
            $pdf->SetFont('Algerian', '', $pt);
            while ($pt > 18 * $k && $pdf->GetStringWidth($x(strtoupper($c['event']))) > 165) {
                $pdf->SetFont('Algerian', '', --$pt);
            }
            $pdf->MultiCell($W, $pt * 0.44, $x(strtoupper($c['event'])), 0, 'C');   // the font has capitals only
            $pdf->Ln(1.5 * $k);
        } else {
            $pdf->SetFont($F, 'B', ($cert ? 22 : 18) * $k);
            $pdf->MultiCell($W, ($cert ? 9.2 : 8) * $k, $x($t('Dein Ticket für ', 'Your ticket for ') . $c['event']), 0, $align);
        }
        $pdf->SetTextColor(0);
        if ($c['dates'] !== '') {
            $pdf->SetFont($F, '', 13 * $k);
            $pdf->MultiCell($W, 6.5 * $k, $x($c['dates']), 0, $align);
        }

        // who and from whom
        if ($cert) {
            $pdf->Ln(3 * $k);
            $y = $pdf->GetY();
            $pdf->SetDrawColor(...$gold);
            $pdf->SetLineWidth(0.5);
            $pdf->Line(75, $y, 135, $y);
            $pdf->SetLineWidth(0.2);
            $pdf->SetDrawColor(0);
            $pdf->SetY($y + 4 * $k);
            $pdf->SetFont($F, '', 10 * $k);
            $pdf->SetTextColor(...$gray);
            $pdf->Cell($W, 5 * $k, $x($t('TICKET FÜR', 'TICKET FOR')), 0, 1, 'C');
            $pdf->SetTextColor(0);
            $pt = 28 * $k;                              // long names: smaller, then wrapped
            $pdf->SetFont($F, 'I', $pt);
            while ($pt > 18 * $k && $pdf->GetStringWidth($x($c['name'])) > 160) {
                $pdf->SetFont($F, 'I', --$pt);
            }
            $pdf->MultiCell($W, $pt * 0.44, $x($c['name']), 0, 'C');
            $pdf->Ln(2 * $k);
            if ($c['from'] !== '') {
                $label = $x($t('Ein Geschenk von: ', 'A gift from: '));
                $from = $x($c['from']);
                $pdf->SetFont($F, '', 12.5 * $k);
                $wl = $pdf->GetStringWidth($label);
                $pdf->SetFont($F, 'B', 12.5 * $k);
                $wf = $pdf->GetStringWidth($from) + 2;
                if ($wl + $wf <= 160) {
                    $pdf->SetX((210 - $wl - $wf) / 2);
                    $pdf->SetFont($F, '', 12.5 * $k);
                    $pdf->Cell($wl, 6 * $k, $label, 0, 0);
                    $pdf->SetFont($F, 'B', 12.5 * $k);
                    $pdf->Cell($wf, 6 * $k, $from, 0, 1);
                } else {
                    $pdf->SetFont($F, '', 12.5 * $k);
                    $pdf->MultiCell($W, 6 * $k, trim($label), 0, 'C');
                    $pdf->SetFont($F, 'B', 12.5 * $k);
                    $pdf->MultiCell($W, 6 * $k, $from, 0, 'C');
                }
            }
        } else {
            $pdf->Ln(5 * $k);
            foreach (array_filter([[$t('Ticket für: ', 'Ticket for: '), $c['name']], [$t('Ein Geschenk von: ', 'A gift from: '), $c['from']]], fn($p) => $p[1] !== '') as [$label, $value]) {
                $pdf->SetFont($F, '', 13 * $k);
                $pdf->Write(6.5 * $k, $x($label));
                $pdf->SetFont($F, 'B', 13 * $k);
                $pdf->Write(6.5 * $k, $x($value));
                $pdf->Ln(6.5 * $k);
            }
        }
        if ($c['msg'] !== '') {
            $pdf->Ln(3 * $k);
            $pdf->SetFont($F, 'I', 14 * $k);
            $pdf->SetX($cert ? 30 : $L);
            $pdf->MultiCell($cert ? 150 : $W, 6.4 * $k, $x($c['msg']), 0, $align);
        }

        // what the ticket includes
        $pdf->Ln(5 * $k);
        $lh = 5.8 * $k;
        if ($pdf->GetY() + 3 * $lh > $limit) {
            $pdf->AddPage();
        }
        if ($cert) {
            $pdf->SetTextColor(...$blue);
        }
        $pdf->SetFont($F, 'B', 12.5 * $k);
        $pdf->Cell($W, 6.5 * $k, $x($t('Dein Ticket umfasst', 'Your ticket includes')), $cert ? 0 : 'B', 1, $align);
        $pdf->SetTextColor(0);
        $pdf->Ln(1.5 * $k);
        if ($cert) {
            foreach ($c['rows'] as [$head, $text]) {
                $draw = function (SWPA_PDF $p) use ($head, $text, $x, $F, $k, $lh) {
                    if ($head !== '') {
                        $p->SetX(30);
                        $p->SetFont($F, 'B', 11 * $k);
                        $p->Cell(150, $lh, $x($head), 0, 1, 'C');
                    }
                    $p->SetX(30);
                    $p->SetFont($F, '', 11 * $k);
                    $p->MultiCell(150, $lh, $x($text), 0, 'C');
                    $p->Ln(1.5 * $k);
                };
                if ($pdf->GetY() + swpa_gift_pdf_height($pdf, $draw) > $limit) {
                    $pdf->AddPage();
                }
                $draw($pdf);
            }
        } else {
            $headW = 0;
            $textW = 0;
            foreach ($c['rows'] as [$head, $text]) {
                $pdf->SetFont($F, 'B', 11 * $k);
                $headW = max($headW, $pdf->GetStringWidth($x($head)));
                $pdf->SetFont($F, '', 11 * $k);
                $textW = max($textW, $pdf->GetStringWidth($x($text)));
            }
            $headW = min(55, $headW + 6);
            $textW = $W - $headW;
            $px = $L;
            foreach ($c['rows'] as [$head, $text]) {
                $pdf->SetFont($F, '', 11 * $k);
                $h = swpa_gift_pdf_height($pdf, fn($m) => $m->MultiCell($textW, $lh, $x($text), 0, 'L'));
                if ($pdf->GetY() + $h > $limit) {
                    $pdf->AddPage();
                }
                $y = $pdf->GetY();
                $pdf->SetXY($px, $y);
                $pdf->SetFont($F, 'B', 11 * $k);
                $pdf->Cell($headW, $lh, $x($head), 0, 0);
                $pdf->SetFont($F, '', 11 * $k);
                $pdf->SetXY($px + $headW, $y);
                $pdf->MultiCell($textW, $lh, $x($text), 0, 'L');
            }
        }
    };

    // hint, consents, documents: at the bottom of the page
    $bx = $cert ? 40 : $L;                          // certificate: a narrow column is easier to read
    $bw = $cert ? 130 : $W;
    [$hintPt, $hintLh, $smallPt] = $cert ? [8.8, 3.9, 8] : [10.5, 4.7, 9];
    $tail = function (SWPA_PDF $p) use ($c, $k, $t, $x, $F, $bx, $bw, $blue, $cert, $hintPt, $hintLh, $smallPt) {
        $p->SetX($bx);
        $p->SetFont($F, '', $hintPt * $k);
        $p->MultiCell($bw, $hintLh * $k, $x($c['hint']), 0, $cert ? 'J' : 'L');
        if ($c['consents'] && $cert) {              // one justified paragraph instead of two columns
            $p->Ln(2.5 * $k);
            $p->SetX($bx);
            $p->SetFont($F, 'B', $smallPt * $k);
            $p->Cell($bw, 4.4 * $k, $x($t('Bei der Anmeldung für dich bestätigt', 'Confirmed for you at registration')), 0, 1);
            $p->SetX($bx);
            $p->SetFont($F, '', $smallPt * $k);
            $p->MultiCell($bw, 3.9 * $k, $x(implode(' • ', $c['consents'])), 0, 'J');
        } elseif ($c['consents']) {
            $p->Ln(2.5 * $k);
            $p->SetX($bx);
            $p->SetFont($F, 'B', $smallPt * $k);
            $p->Cell($bw, 4.4 * $k, $x($t('Bei der Anmeldung für dich bestätigt', 'Confirmed for you at registration')), 0, 1);
            $p->SetFont($F, '', $smallPt * $k);
            foreach (array_chunk($c['consents'], 2) as $pair) {
                $y = $p->GetY();
                $end = $y;
                foreach ($pair as $i => $text) {
                    $p->SetXY($bx + $i * $bw / 2, $y);
                    $p->MultiCell($bw / 2 - 3, 4.1 * $k, $x('• ' . $text), 0, 'L');
                    $end = max($end, $p->GetY());
                }
                $p->SetY($end);
            }
        }
        if ($c['links']) {
            $p->Ln(1.5 * $k);
            foreach ($c['links'] as [$label, $url]) {
                $line = $x("$label: $url");
                for ($pt = $smallPt * $k; $pt > 5; $pt -= 0.5) {
                    $p->SetFont($F, '', $pt);
                    if ($p->GetStringWidth($line) <= $bw - 2) {
                        break;
                    }
                }
                $p->SetX($bx);
                $p->SetTextColor(...$blue);
                $p->Cell($bw, 4.2 * $k, $line, 0, 1, 'L', false, $url);
                $p->SetTextColor(0);
            }
        }
    };
    $h = swpa_gift_pdf_height($pdf, $tail);
    if ($cert) {                                    // centre the main part between the header and the small print
        $free = $limit - $h - $pdf->GetY() - swpa_gift_pdf_height($pdf, $main);
        if ($free > 4 * $k) {
            $pdf->SetY($pdf->GetY() + min($free / 2, $free - 4 * $k));
        }
    }
    $main($pdf);
    if ($pdf->GetY() + 4 * $k + $h > $limit) {
        if (!$anyway) {
            return null;
        }
        $pdf->AddPage();
    } else {
        $pdf->SetY($limit - $h);
    }
    if ($pdf->PageNo() > 1 && !$anyway) {
        return null;
    }
    $tail($pdf);
    return $pdf;
}

/** Write the ticket confirmation to a temp file (mail attachment). Caller deletes it. */
function swpa_gift_pdf_file(int $id): ?string {
    $pdf = swpa_gift_pdf($id);
    if ($pdf === null) {
        return null;
    }
    $dir = trailingslashit(get_temp_dir()) . 'swpa-' . wp_generate_password(8, false);
    wp_mkdir_p($dir);
    $f = "$dir/" . swpa_gift_filename(swpa_reg_get($id));
    file_put_contents($f, $pdf);
    return $f;
}

/** File name with the name of the gifted person, never with the invoice number. */
function swpa_gift_filename(array $reg): string {
    return swpa_t($reg['lang'], 'Ticketbestaetigung-', 'Ticket-confirmation-') . sanitize_file_name(remove_accents(swpa_gift_recipient($reg))) . '.pdf';
}
