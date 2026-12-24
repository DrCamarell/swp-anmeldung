<?php
/* Public registration form: shortcode [swp_anmeldung event="tds-2027" lang="de|en"] and REST route swpa/v1/register. */

defined('ABSPATH') || exit;

add_shortcode('swp_anmeldung', 'swpa_shortcode');

add_action('rest_api_init', function () {
    register_rest_route('swpa/v1', '/register', [
        'methods' => 'POST', 'callback' => 'swpa_rest_register', 'permission_callback' => '__return_true',
    ]);
});

function swpa_shortcode($atts): string {
    $a = shortcode_atts(['event' => '', 'lang' => 'de', 'preview' => ''], $atts);
    $preview = $a['preview'] === '1' && current_user_can(SWPA_CAP);
    $lang = swpa_lang($a['lang']);
    $t = fn($de, $en) => esc_html(swpa_t($lang, $de, $en));
    $cfg = swpa_event_by_slug((string) $a['event']);
    if (!$cfg) {
        return current_user_can(SWPA_CAP) ? '<p><strong>SWP Anmeldung: Event „' . esc_html($a['event']) . '“ nicht gefunden.</strong></p>' : '';
    }
    $state = swpa_event_state($cfg);
    $admin = current_user_can(SWPA_CAP);
    $out = '';
    if ($state !== 'open') {
        if ($state === 'before') {
            $when = wp_date($lang === 'en' ? 'j F Y, g:i a' : 'd.m.Y, H:i \U\h\r', swpa_local_ts($cfg['open']));
            $out .= '<p class="swpa-state">' . $t("Die Anmeldung öffnet am $when.", "Registration opens on $when.") . '</p>';
        } elseif ($state === 'after') {
            $out .= '<p class="swpa-state">' . $t('Die Anmeldung ist geschlossen.', 'Registration is closed.') . '</p>';
        }
        if (!$admin) {
            return $out;
        }
        if (!$preview) {
            $out .= '<p class="swpa-preview">Nur für Admins sichtbar: Anmeldungen hier werden gespeichert und verschickt (echte Rechnungsnummer). Zum Testen besser die Vorschau unter Anmeldungen → Events benutzen.</p>';
        }
    }
    if (!empty($cfg['test']) && !$preview) {
        $out .= '<p class="swpa-preview swpa-testmode"><strong>' . $t('Testlauf', 'Test run') . '</strong> – '
            . $t('Anmeldungen sind gerade nur ein Test und nicht gültig. Rechnungen sind als TESTLAUF markiert – bitte nichts bezahlen.',
                 'Registrations are only a test right now and not valid. Invoices are marked TEST RUN – please do not pay.') . '</p>';
    }
    if ($preview) {
        $out .= '<p class="swpa-preview"><strong>Vorschau</strong> – Absenden prüft nur die Eingaben und zeigt die Bestätigungsmail. Es wird nichts gespeichert und keine E-Mail verschickt.</p>';
    }
    wp_enqueue_style('swpa-form', SWPA_URL . 'assets/form.css', [], SWPA_VERSION);
    wp_enqueue_script('swpa-form', SWPA_URL . 'assets/form.js', [], SWPA_VERSION, true);

    $counts = swpa_item_counts($cfg['id']);
    $L = fn($o) => esc_html(swpa_t($lang, $o['de'], $o['en']));
    $f = fn($name, $label, $type = 'text', $req = true, $extra = '', $help = '') =>
        "<label class=\"swpa-field\"><span>$label" . ($req ? ' *' : '') . "</span><input type=\"$type\" name=\"$name\"" . ($req ? ' required' : '') . " $extra>"
        . ($help !== '' ? "<small>$help</small>" : '') . '</label>';

    $out .= '<form class="swpa-form" novalidate data-endpoint="' . esc_url(rest_url('swpa/v1/register')) . '"'
        . (is_user_logged_in() ? ' data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '"' : '')
        . ' data-lang="' . $lang . '" data-day-prices="' . esc_attr(wp_json_encode(array_values($cfg['day_prices'] ?? []))) . '" data-workshop-pct="' . esc_attr((string) swpa_workshop_pct($cfg)) . '" data-workshop-price="' . esc_attr((string) (swpa_workshop_price($cfg) ?? '')) . '" data-workshop-combo="' . esc_attr((string) (swpa_workshop_combo($cfg) ?? '')) . '" data-rank-fee="' . esc_attr((string) (float) ($cfg['rank_fee'] ?? 0)) . '" data-rank-mode="' . esc_attr((string) ($cfg['rank_mode'] ?? 'each')) . '">';
    $out .= ($preview ? '<input type="hidden" name="preview" value="1">' : '') . '<input type="hidden" name="event" value="' . esc_attr($cfg['slug']) . '"><input type="hidden" name="lang" value="' . $lang . '">';
    $out .= '<div class="swpa-hp" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>';
    $info = swpa_t($lang, $cfg['info_de'], $cfg['info_en']);
    if ($info !== '') {
        $out .= '<div class="swpa-info">' . wp_kses_post(wpautop($info)) . '</div>';
    }

    // base ticket price, large at the top
    if (!empty($cfg['day_prices'])) {
        $bp = [];
        foreach ($cfg['day_prices'] as $i => $p) {
            $bp[] = ($i === 0 ? $t('1 Tag', '1 day') : ($i + 1) . ' ' . $t('Tage', 'days')) . ' <strong>' . esc_html(swpa_money((float) $p, $lang)) . '</strong>';
        }
        $out .= '<div class="swpa-baseprice"><div class="swpa-baseprice-main">' . $t('Grundticketpreis', 'Base ticket price') . ': ' . implode(' / ', $bp) . '</div>'
            . '<div class="swpa-baseprice-note">' . $t('Dein Preis passt sich individuell an deine Auswahl an (Turniere, Workshops, Extras). Die Summe siehst du unten und laufend beim Auswählen.',
                                                       'Your price adapts to your selection (tournaments, workshops, extras). You see the total below and while you choose.') . '</div></div>';
    }

    // person (gift tickets: form.js swaps the texts marked with data-gift-text and shows the .swpa-gift-only parts)
    $giftOn = !empty($cfg['gift']);
    $swap = fn($plain, $gifted) => $giftOn ? '<span data-gift-text="' . $gifted . '">' . $plain . '</span>' : $plain;
    $out .= '<fieldset><legend>' . $swap($t('Teilnehmer*in', 'Participant'), $t('Beschenkte Person', 'Gift recipient')) . '</legend>';
    if ($giftOn) {
        $out .= '<label class="swpa-check swpa-gift-toggle"><input type="checkbox" name="gift" value="1"> <span>' . $t('Das ist ein Geschenk', 'This is a gift') . '</span></label>'
            . '<p class="swpa-hint swpa-gift-only" hidden>' . $t('Die Angaben hier sind die der beschenkten Person – nur die E-Mail-Adresse ist deine. Alle E-Mails gehen an dich.',
                                                            'Enter the details of the person you are giving the ticket to – only the e-mail address is yours. All e-mails go to you.') . '</p>';
    }
    $out .= '<div class="swpa-grid">'
        . $f('first', $t('Vorname', 'First name'), 'text', true, 'autocomplete="given-name"')
        . $f('last', $t('Nachname', 'Last name'), 'text', true, 'autocomplete="family-name"')
        . $f('email', $swap($t('E-Mail', 'E-mail'), swpa_event_free($cfg) ? $t('Deine E-Mail (für das Ticket)', 'Your e-mail (for the ticket)')
            : $t('Deine E-Mail (für Rechnung und Ticket)', 'Your e-mail (for invoice and ticket)')), 'email', true, 'autocomplete="email"')
        . (swpa_event_free($cfg) ? '' : $f('nationality', $t('Nationalität', 'Nationality'), 'text', true, '', $t('Nur für organisatorische Zwecke.', 'Only used for organisational purposes.')))
        . $f('club', $t('Verein', 'Club'), 'text', true, 'autocomplete="organization"');
    if (swpa_event_hr_ask($cfg)) {
        $out .= '<div class="swpa-hr">' . $f('hr_id', $t('HEMA-Ratings-ID', 'HEMA Ratings ID'), 'text', true, 'inputmode="numeric" pattern="\\d*" maxlength="8"',
            $t('Die Zahl aus deinem Profil-Link, z.B. hemaratings.com/fighters/details/123456/. Wenn du noch keine ID hast: 000.',
               'The number from your profile link, e.g. hemaratings.com/fighters/details/123456/. If you have no ID yet: 000.'))
            . '<details class="swpa-hrhelp"><summary>' . $t('So findest du die ID', 'How to find the ID') . '</summary><ol>'
            . '<li>' . $t('Auf hemaratings.com nach dem Namen suchen.', 'Search for the name on hemaratings.com.') . '</li>'
            . '<li>' . $t('Profil öffnen.', 'Open the profile.') . '</li>'
            . '<li>' . $t('Die Zahl aus der Adresszeile übernehmen, z. B. ', 'Take the number from the address bar, e.g. ') . 'hemaratings.com/fighters/details/<strong>123456</strong>/.</li></ol>'
            . '<p>' . $t('Nicht gefunden? Dann 000 eintragen.', 'Not found? Then enter 000.') . '</p></details></div>';
    }
    if ($cfg['ddhf'] && !swpa_event_free($cfg)) {
        $out .= '<label class="swpa-field swpa-wide"><span>' . esc_html(swpa_t($lang, $cfg['ddhf_label_de'] ?? 'DDHF', $cfg['ddhf_label_en'] ?? 'DDHF'))
            . ' *</span><select name="ddhf" required><option value="">–</option>';
        foreach ($cfg['ddhf'] as $o) {
            $out .= '<option value="' . esc_attr($o['key']) . '">' . $L($o) . '</option>';
        }
        $help = swpa_t($lang, $cfg['ddhf_help_de'] ?? '', $cfg['ddhf_help_en'] ?? '');
        $out .= '</select>' . ($help !== '' ? '<small>' . esc_html($help) . '</small>' : '') . '</label>';
    }
    $out .= '</div>';
    if ($giftOn) {
        $out .= '<div class="swpa-gift-only swpa-gift-box" hidden>'
            . $f('gift_from', $t('Geschenk von (freiwillig)', 'Gift from (optional)'), 'text', false, 'maxlength="' . SWPA_GIFT_FROM_MAX . '" autocomplete="off" disabled',
                 $t('So steht es auf der Ticketbestätigung.', 'Shown on the ticket confirmation.'))
            . '<label class="swpa-field"><span>' . $t('Gruß (freiwillig)', 'Message (optional)') . '</span><textarea name="gift_msg" rows="3" maxlength="' . SWPA_GIFT_MSG_MAX . '" disabled></textarea>'
            . '<small>' . $t('Höchstens ' . SWPA_GIFT_MSG_MAX . ' Zeichen.', 'At most ' . SWPA_GIFT_MSG_MAX . ' characters.') . '</small></label>'
            . '<div class="swpa-question"><span class="swpa-qlabel">' . $t('Aussehen der Ticketbestätigung', 'Design of the ticket confirmation') . '</span>';
        foreach (SWPA_GIFT_DESIGNS as $k => $l) {
            $out .= '<label class="swpa-radio"><input type="radio" name="gift_design" value="' . $k . '"' . ($k === array_key_first(SWPA_GIFT_DESIGNS) ? ' checked' : '') . ' disabled> ' . $t(...$l) . '</label>';
        }
        $out .= '</div><p class="swpa-hint">' . $t('Die Bestätigung enthält keinen Preis. Du bekommst sie per E-Mail und gibst sie selbst weiter.',
                                                   'The confirmation shows no price. You receive it by e-mail and pass it on yourself.') . '</p></div>';
    }
    $out .= '</fieldset>';

    // items per day
    $out .= '<fieldset><legend>' . $t('Turniere, Workshops & Extras', 'Tournaments, workshops & extras') . '</legend>';
    if (!empty($cfg['day_prices'])) {
        $parts = [];
        foreach ($cfg['day_prices'] as $i => $p) {
            $parts[] = ($i === 0 ? $t('1 Tag', '1 day') : ($i + 1) . ' ' . $t('Tage', 'days')) . ': ' . swpa_money((float) $p, $lang);
        }
        $out .= '<p class="swpa-hint">' . $t('Ticket mit Turnier- und/oder Workshopteilnahme', 'Ticket with tournament and/or workshop participation')
            . ' – ' . esc_html(implode(', ', $parts)) . '. '
            . (swpa_workshop_price($cfg) !== null ? esc_html(swpa_t($lang, 'Nur Workshop (ohne Turnier): ', 'Workshop only (no tournament): ') . swpa_money(swpa_workshop_price($cfg), $lang) . '. ')
                . (swpa_workshop_combo($cfg) !== null ? esc_html(swpa_t($lang, 'Turnier an einem Tag und Workshop an einem anderen Tag: ', 'Tournament on one day and workshop on another day: ') . swpa_money(swpa_workshop_combo($cfg), $lang) . '. ') : '')
            : (swpa_workshop_pct($cfg) < 100 ? esc_html(swpa_t($lang, 'Nur Workshop (ohne Turnier): ', 'Workshop only (no tournament): ')
                . rtrim(rtrim(number_format(swpa_workshop_pct($cfg), 1, $lang === 'en' ? '.' : ',', ''), '0'), '.,') . ' % '
                . swpa_t($lang, 'davon', 'of that')) . '. ' : ''))
            . $t('Besucher*innen zahlen nichts.', 'Spectators are free.') . '</p>';
    }
    if ((float) ($cfg['rank_fee'] ?? 0) > 0) {
        $rh = trim(swpa_t($lang, $cfg['rank_help_de'] ?? '', ($cfg['rank_help_en'] ?? '') ?: ($cfg['rank_help_de'] ?? '')));
        $out .= '<p class="swpa-hint swpa-rank-hint"><strong>' . esc_html(swpa_t($lang, $cfg['rank_de'] ?? 'Ranglistenpauschale (DDHF)', ($cfg['rank_en'] ?? '') ?: 'Ranking fee (DDHF)')) . ': '
            . esc_html(swpa_money((float) $cfg['rank_fee'], $lang)) . ' ' . esc_html(($cfg['rank_mode'] ?? 'each') === 'once' ? swpa_t($lang, 'einmal je Anmeldung', 'once per registration') : swpa_t($lang, 'je DDHF-Turnier', 'per DDHF tournament'))
            . (($cfg['rank_mode'] ?? 'each') !== 'once' && ($nd = count(array_filter($cfg['items'], fn($it) => swpa_item_counts_for($it, 'ddhf')))) > 1
                ? esc_html(swpa_t($lang, ' (bis zu ' . swpa_money((float) $cfg['rank_fee'] * $nd, $lang) . ' bei allen ' . $nd . ' Turnieren)', ' (up to ' . swpa_money((float) $cfg['rank_fee'] * $nd, $lang) . ' for all ' . $nd . ' tournaments)')) : '')
            . '</strong>' . ($rh !== '' ? ' – ' . esc_html($rh) : '') . '</p>';
    }
    $rankEach = (float) ($cfg['rank_fee'] ?? 0) > 0 && ($cfg['rank_mode'] ?? 'each') !== 'once';
    $days = $cfg['days'];
    $days[] = ['key' => '', 'de' => 'Weitere', 'en' => 'More'];
    foreach ($days as $day) {
        $items = array_filter($cfg['items'], fn($it) => $it['day'] === $day['key']);
        if (!$items) {
            continue;
        }
        $out .= '<div class="swpa-day"><h4>' . $L($day) . '</h4>';
        // items in the order set in the backend (not grouped by type)
        foreach ($items as $it) {
            $g = $it['group'];
            $full = $it['cap'] > 0 && ($counts[$it['key']] ?? 0) >= $it['cap'];
            $left = $it['cap'] > 0 && !$full ? $it['cap'] - ($counts[$it['key']] ?? 0) : null;
            $out .= '<label class="swpa-item swpa-' . $g . ($full ? ' swpa-full' : '') . '">'
                . '<input type="checkbox" name="items[]" value="' . esc_attr($it['key']) . '" data-price="' . esc_attr($it['price'])
                . '" data-ddhf="' . (swpa_item_counts_for($it, 'ddhf') ? 1 : 0) . '" data-liga="' . (swpa_item_counts_for($it, 'liga') ? 1 : 0)
                . '" data-group="' . $g . '" data-day="' . esc_attr($it['day']) . '"' . ($full ? ' disabled' : '') . '>'
                . '<span class="swpa-label">' . $L($it)
                . swpa_item_help_html($it, $lang)
                . '</span>'
                . '<span class="swpa-price">' . esc_html($it['price'] > 0 ? '+ ' . swpa_money($it['price'], $lang)
                    : ($rankEach && swpa_item_counts_for($it, 'ddhf') ? '+ ' . swpa_money((float) $cfg['rank_fee'], $lang)   // ranking fee per DDHF tournament: shown as the price on the right
                    : (in_array($g, ['tournament', 'workshop'], true) && !empty($cfg['day_prices']) ? swpa_t($lang, 'im Ticket', 'in ticket') : swpa_t($lang, 'kostenlos', 'free')))) . '</span>'
                . ($full ? '<span class="swpa-note">' . $t('ausgebucht', 'fully booked') . '</span>' : '')
                . ((float) ($cfg['rank_fee'] ?? 0) > 0 && swpa_item_counts_for($it, 'ddhf') ? '<span class="swpa-note swpa-rank-note">' . esc_html(($rankEach ? '' : '+ ' . swpa_money((float) $cfg['rank_fee'], $lang) . ' ') . swpa_t($lang, 'Ranglistenpauschale', 'ranking fee')) . '</span>' : '')
                . ($left !== null && $left <= 5 ? '<span class="swpa-note">' . $t("noch $left Plätze", "$left places left") . '</span>' : '')
                . '</label>';
        }
        $out .= '</div>';
    }
    $out .= '<p class="swpa-hint">' . $t('Leihwaffen gibt es nur zusammen mit einem Turnier am selben Tag; die Waffe bleibt am Pool.',
                                        'Loaner weapons are only available together with a tournament on the same day; the weapon stays at the pool.') . '</p>';
    $out .= '</fieldset>';
    $out .= swpa_form_shirts($cfg, $lang);

    // emergency contact (form.js shows it once a tournament or workshop is chosen)
    if (swpa_event_emergency($cfg)) {
        $out .= '<fieldset class="swpa-emergency"><legend>' . $t('Notfallkontakt', 'Emergency contact') . (swpa_emergency_optional($cfg) ? ' <small>(' . $t('optional', 'optional') . ')</small>' : '') . '</legend>'
            . '<p class="swpa-hint">' . $swap($t('Wen sollen wir anrufen, wenn dir etwas passiert? Wir nutzen die Angaben nur im Notfall. Bitte sag der Person Bescheid.',
                                         'Whom should we call if something happens to you? We only use this in an emergency. Please let the person know.'),
                $t('Wen sollen wir anrufen, wenn der beschenkten Person etwas passiert? Wir nutzen die Angaben nur im Notfall. Kennst du niemanden, lass die Felder leer, wenn das erlaubt ist.',
                   'Whom should we call if something happens to the gift recipient? We only use this in an emergency. If you do not know anyone, leave the fields empty where allowed.')) . '</p><div class="swpa-grid">'
            . $f('ec_name', $t('Name des Notfallkontakts', 'Name of emergency contact'), 'text', !swpa_emergency_optional($cfg), 'maxlength="120" autocomplete="off"')
            . $f('ec_phone', $t('Telefon des Notfallkontakts', 'Phone of emergency contact'), 'tel', !swpa_emergency_optional($cfg), 'maxlength="40" autocomplete="off"', $t('Am besten mit Ländervorwahl, z.B. +49 …', 'Preferably with country code, e.g. +49 …'))
            . '</div></fieldset>';
    }

    // questions
    if (!empty($cfg['questions'])) {
        $out .= '<fieldset><legend>' . $t('Weitere Fragen', 'More questions') . '</legend>';
        foreach ($cfg['questions'] as $q) {
            $out .= '<div class="swpa-question"><span class="swpa-qlabel">' . $L($q) . ($q['required'] ? ' *' : '') . '</span>';
            $help = swpa_t($lang, $q['help_de'] ?? '', $q['help_en'] ?? '');
            if ($help !== '') {
                $out .= '<small>' . esc_html($help) . '</small>';
            }
            foreach ($q['options'] as $o) {
                $out .= '<label class="swpa-radio"><input type="radio" name="answers[' . esc_attr($q['key']) . ']" value="' . esc_attr($o['key']) . '"'
                    . ($q['required'] ? ' required' : '') . '> ' . $L($o) . '</label>';
            }
            $out .= '</div>';
        }
        $out .= '</fieldset>';
    }

    // billing
    if (!swpa_event_free($cfg)) {   // free event: no billing address
        $out .= '<fieldset><legend>' . $t('Rechnungsadresse', 'Billing address') . '</legend><div class="swpa-grid">'
            . $f('bill_name', $t('Name / Firma', 'Name / company'), 'text', true, 'autocomplete="name"')
            . $f('bill_street', $t('Straße und Hausnummer', 'Street and number'), 'text', true, 'autocomplete="street-address"')
            . $f('bill_zip', $t('PLZ', 'Postcode'), 'text', true, 'autocomplete="postal-code"')
            . $f('bill_city', $t('Ort', 'City'), 'text', true, 'autocomplete="address-level2"')
            . $f('bill_country', $t('Land', 'Country'), 'text', true, 'autocomplete="country-name" value="' . $t('Deutschland', 'Germany') . '"')
            . '</div></fieldset>';
    }

    // payment
    $free = swpa_event_free($cfg);   // free event: no payment question
    $out .= '<fieldset><legend>' . ($free ? $t('Anmerkung', 'Note') : $t('Zahlung', 'Payment')) . '</legend>';
    foreach ($free ? [] : $cfg['payments'] as $i => $p) {
        $out .= '<label class="swpa-radio"><input type="radio" name="payment" value="' . $p . '"' . ($i === 0 ? ' checked' : '') . '> '
            . esc_html(swpa_t($lang, ...SWPA_PAYMENTS[$p])) . '</label>';
    }
    if (!$free && in_array('cash', $cfg['payments'], true) && swpa_cash_rule($cfg) !== 'free') {
        $s = swpa_settings();
        $mail = is_email($s['reply_to'] ?? '') ? $s['reply_to'] : ($s['notify'] ?? '');
        $hint = swpa_cash_rule($cfg) === 'code'
            ? $t('Barzahlung ist nur nach Rücksprache möglich: Schreib uns kurz, dann bekommst du einen Barzahl-Code.',
                 'Cash payment is only possible after talking to us: send us a short message and you will get a cash code.')
            : $t('Mit Shirt-Bestellung ist Barzahlung nur nach Rücksprache möglich: Schreib uns kurz, dann bekommst du einen Barzahl-Code.',
                 'With a shirt order, cash payment is only possible after talking to us: send us a short message and you will get a cash code.');
        $out .= '<div class="swpa-cashcode" hidden data-rule="' . esc_attr(swpa_cash_rule($cfg)) . '">'
            . $f('cash_code', $t('Barzahl-Code', 'Cash code'), 'text', false, 'maxlength="32" autocomplete="off"',
                 $hint . (is_email($mail) ? ' ' . esc_html($mail) : '')) . '</div>';
    }
    if (!empty($cfg['codes'])) {
        $out .= $f('code', $t('Rabattcode (optional)', 'Discount code (optional)'), 'text', false, 'maxlength="32" autocomplete="off" class="swpa-code"',
            $t('Auch für Kampfrichter*innen-, Orga- und Instruktor*innen-Tickets. Wenn du keinen Code hast, sprich bitte vorher mit dem Event-Team. Der Rabatt wird beim Absenden geprüft und in Bestätigung und Rechnung abgezogen.',
               'Also for judge, organiser and instructor tickets. If you do not have a code, please talk to the event team first. The discount is checked on submission and deducted in the confirmation and invoice.'));
    }
    $out .= '<label class="swpa-field swpa-wide"><span>' . $t('Anmerkung (optional)', 'Note (optional)') . '</span><textarea name="note" rows="3" maxlength="1000"></textarea></label>';
    $out .= '</fieldset>';

    // consents
    $out .= '<fieldset><legend>' . $t('Zustimmungen', 'Consents') . '</legend>';
    if ($giftOn) {
        $out .= '<p class="swpa-gift-only swpa-gift-note" hidden><strong>' . $t('Du bestätigst die folgenden Punkte im Auftrag der beschenkten Person. Bitte sprich sie mit ihr ab und gib ihr die Ticketbestätigung weiter.',
            'You confirm the following points on behalf of the gift recipient. Please agree them with that person and pass on the ticket confirmation.') . '</strong></p>';
    }
    foreach ($cfg['consents'] as $c) {
        $txt = $L($c);
        $nogift = $giftOn && swpa_consent_is_photo($c) ? ' data-nogift' : '';   // photos: the gifted person decides at check-in
        if ($c['key'] === 'privacy' && $cfg['privacy_url']) {
            $txt .= ' <a href="' . esc_url($cfg['privacy_url']) . '" target="_blank" rel="noopener">' . $t('Datenschutzhinweise', 'Privacy notice') . '</a>';
        }
        $docUrl = $lang === 'en' && !empty($c['url_en']) ? $c['url_en'] : ($c['url'] ?? '');   // English link if set, else the (German) one
        if (!empty($docUrl)) {
            $txt .= ' <a href="' . esc_url($docUrl) . '" target="_blank" rel="noopener">(' . $t('Dokument', 'document') . ')</a>';
        }
        $when = ($c['when'] ?? '') !== '' ? ' data-when="' . esc_attr($c['when']) . '"' : '';   // form.js shows it only with a matching tournament
        if (($c['type'] ?? 'check') === 'yesno') {
            $n = 'consents[' . esc_attr($c['key']) . ']';
            $out .= '<div class="swpa-question"' . $when . $nogift . '><span>' . $txt . ($c['required'] ? ' *' : '') . '</span>'
                . '<label class="swpa-radio"><input type="radio" name="' . $n . '" value="yes"' . ($c['required'] ? ' required' : '') . '> ' . $t('Ja, ich willige ein.', 'Yes, I consent.') . '</label>'
                . '<label class="swpa-radio"><input type="radio" name="' . $n . '" value="no"> ' . $t('Nein, ich willige nicht ein.', 'No, I do not consent.') . '</label></div>';
        } else {
            $out .= '<label class="swpa-check"' . $when . $nogift . '><input type="checkbox" name="consents[' . esc_attr($c['key']) . ']" value="1"'
                . ($c['required'] ? ' required' : '') . '> <span>' . $txt . ($c['required'] ? ' *' : '') . '</span></label>';
        }
    }
    $out .= '</fieldset>';

    $out .= '<div class="swpa-total">' . $t('Summe', 'Total') . ': <strong data-total>' . esc_html(swpa_money(0, $lang)) . '</strong></div>'
        . '<div class="swpa-errors" role="alert"></div>'
        . '<div class="swpa-wait" hidden data-endpoint="' . esc_url(rest_url('swpa/v1/waitlist')) . '"><p><strong>' . $t('Leider ausgebucht – du kannst dich auf die Warteliste setzen.', 'Sorry, fully booked – you can join the waiting list.') . '</strong> '
        . $t('Wir nutzen deinen Namen und deine E-Mail-Adresse oben und schreiben dir, sobald ein Platz frei wird. Ein Platz ist bis dahin nicht reserviert.', 'We use the name and e-mail address entered above and will write to you when a place is free. No place is reserved until then.') . '</p>'
        . '<label class="swpa-field"><span>' . $t('Wunsch / Hinweis (optional)', 'Wish / note (optional)') . '</span><input type="text" name="wait_note" maxlength="300" placeholder="' . $t('z. B. welches Turnier', 'e.g. which tournament') . '"></label>'
        . '<button type="button" class="swpa-wait-btn">' . $t('Auf die Warteliste setzen', 'Join the waiting list') . '</button></div>'
        . '<button type="submit" class="swpa-submit">' . $t('Verbindlich anmelden', 'Register now') . '</button>'
        . '<p class="swpa-hint">* ' . $t('Pflichtfeld', 'required') . '</p>'
        . '</form><div class="swpa-done" hidden></div>';
    return $out;
}

/** Short hint under an item, with a link to the event page if one is set. */
function swpa_item_help_html(array $it, string $lang): string {
    $txt = swpa_t($lang, $it['help_de'] ?? '', ($it['help_en'] ?? '') ?: ($it['help_de'] ?? ''));
    $de = (string) (($it['help_url_de'] ?? '') ?: ($it['help_url'] ?? ''));   // an old single link counts as the German one
    $url = $lang === 'en' ? (string) (($it['help_url_en'] ?? '') ?: $de) : $de;
    if ($txt === '' && $url === '') {
        return '';
    }
    return '<small class="swpa-item-help">' . esc_html($txt)
        . ($url !== '' ? ' <a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html(swpa_t($lang, 'Details auf der Event-Seite', 'Details on the event page')) . '</a>' : '') . '</small>';
}

/** Shirt section of the form: mockups with live text preview, rows of cut/size/text added with a button (form.js). */
function swpa_form_shirts(array $cfg, string $lang): string {
    if (!swpa_shirt_open($cfg)) {
        return '';
    }
    $s = swpa_shirt_cfg($cfg);
    $t = fn($de, $en) => esc_html(swpa_t($lang, $de, $en));
    $name = swpa_t($lang, $s['de'], $s['en'] !== '' ? $s['en'] : $s['de']);
    if ($s['module'] === 'tds') {
        return swpa_form_shirts_tds($cfg, $s, $lang, $name);
    }
    $cuts = array_map(fn($c) => ['key' => $c['key'], 'label' => swpa_t($lang, $c['de'], $c['en'] !== '' ? $c['en'] : $c['de']), 'sizes' => $c['sizes']], $s['cuts']);
    $until = swpa_shirt_until_ts($cfg);
    $out = '<fieldset class="swpa-shirts" data-cuts="' . esc_attr(wp_json_encode($cuts)) . '" data-price="' . esc_attr((string) $s['price'])
        . '" data-name-price="' . esc_attr((string) $s['name_price']) . '" data-max="' . (int) $s['max'] . '" data-name-max="' . (int) $s['name_max'] . '">'
        . '<legend>' . esc_html($name) . ' <small>(' . $t('optional', 'optional') . ')</small></legend>';
    $imgs = '';
    foreach (['img_front' => ['vorne', 'front'], 'img_back' => ['hinten', 'back']] as $k => $l) {
        $url = $s[$k] ? wp_get_attachment_image_url((int) $s[$k], 'large') : '';
        if (!$url) {
            continue;
        }
        $imgs .= '<figure class="swpa-mockup' . ($k === 'img_back' ? ' swpa-mockup-back' : '') . '"><img src="' . esc_url($url) . '" alt="' . esc_attr($name . ' ' . swpa_t($lang, ...$l)) . '">'
            . ($k === 'img_back' ? '<span class="swpa-print" aria-hidden="true" style="left:' . (float) $s['text_x'] . '%;top:' . (float) $s['text_y'] . '%;color:' . esc_attr($s['text_color'])
                . ';--swpa-print-size:' . (float) $s['text_size'] . '"></span>' : '')
            . '<figcaption>' . $t(...$l) . '</figcaption></figure>';
    }
    if ($imgs !== '') {
        $out .= '<div class="swpa-mockups">' . $imgs . '</div>';
    }
    $info = swpa_t($lang, $s['info_de'], $s['info_en']);
    if ($info !== '') {
        $out .= '<div class="swpa-info">' . wp_kses_post(wpautop($info)) . '</div>';
    }
    $out .= '<p class="swpa-hint">' . esc_html(swpa_money((float) $s['price'], $lang) . ' ' . swpa_t($lang, 'pro Shirt', 'per shirt'))
        . ((float) $s['name_price'] > 0 ? esc_html(', ' . swpa_t($lang, 'Aufdruck hinten', 'print on the back') . ' + ' . swpa_money((float) $s['name_price'], $lang)) : esc_html(', ' . swpa_t($lang, 'Aufdruck hinten ohne Aufpreis', 'print on the back at no extra cost')))
        . '. ' . esc_html(swpa_t($lang, "Text hinten optional, höchstens {$s['name_max']} Zeichen.", "Text on the back optional, at most {$s['name_max']} characters."))
        . ($until ? ' ' . esc_html(swpa_t($lang, 'Bestellbar bis ' . wp_date('d.m.Y', $until) . '.', 'Can be ordered until ' . wp_date('j F Y', $until) . '.')) : '')
        . ' ' . $t('Die Vorschau ist nur ein Anhaltspunkt.', 'The preview is only a rough guide.') . '</p>'
        . '<div class="swpa-shirt-rows"></div>'
        . '<button type="button" class="swpa-shirt-add">+ ' . esc_html(swpa_t($lang, 'Shirt hinzufügen', 'Add shirt')) . '</button>'
        . '<template class="swpa-shirt-tpl"><div class="swpa-shirt-row">'
        . '<label class="swpa-field"><span>' . $t('Schnitt', 'Cut') . ' *</span><select data-f="cut" required></select></label>'
        . '<label class="swpa-field"><span>' . $t('Größe', 'Size') . ' *</span><select data-f="size" required></select></label>'
        . '<label class="swpa-field"><span>' . $t('Text hinten (optional)', 'Text on the back (optional)') . '</span><input type="text" data-f="name" maxlength="' . (int) $s['name_max'] . '" autocomplete="off"></label>'
        . '<span class="swpa-shirt-price"></span>'
        . '<button type="button" class="swpa-shirt-del" title="' . $t('Entfernen', 'Remove') . '" aria-label="' . $t('Entfernen', 'Remove') . '">✕</button>'
        . '</div></template></fieldset>';
    return $out;
}

/** TdS shirt section: per shirt a size and the module (mockup, fencers, slogan, name) from assets/tds-shirt. */
function swpa_form_shirts_tds(array $cfg, array $s, string $lang, string $name): string {
    $base = SWPA_URL . 'assets/tds-shirt/';
    wp_enqueue_style('swpa-tds-shirt', $base . 'tds-shirt.css', [], SWPA_VERSION);
    wp_enqueue_script('swpa-tds-meta', $base . 'assets/meta.js', [], SWPA_VERSION, true);
    wp_enqueue_script('swpa-tds-shirt', $base . 'tds-shirt.js', ['swpa-tds-meta'], SWPA_VERSION, true);
    $t = fn($de, $en) => esc_html(swpa_t($lang, $de, $en));
    $until = swpa_shirt_until_ts($cfg);
    $out = '<fieldset class="swpa-shirts swpa-shirts-tds" data-tds="1" data-tds-base="' . esc_url($base) . '" data-price="' . esc_attr((string) $s['price']) . '" data-name-price="0" data-max="' . (int) $s['max'] . '">'
        . '<legend>' . esc_html($name) . ' <small>(' . $t('optional', 'optional') . ')</small></legend>';
    $info = swpa_t($lang, $s['info_de'], $s['info_en']);
    if ($info !== '') {
        $out .= '<div class="swpa-info">' . wp_kses_post(wpautop($info)) . '</div>';
    }
    $out .= '<p class="swpa-hint">' . esc_html(swpa_money((float) $s['price'], $lang) . ' ' . swpa_t($lang, 'pro Shirt', 'per shirt'))
        . '. ' . $t('Unisex, Farbe Navy, Größen XS–2XL. Fechterpaar und Spruch wählst du unten für jedes Shirt.', 'Unisex, navy, sizes XS–2XL. You choose the fencers and the slogan for each shirt below.')
        . ($until ? ' ' . esc_html(swpa_t($lang, 'Bestellbar bis ' . wp_date('d.m.Y', $until) . '.', 'Can be ordered until ' . wp_date('j F Y', $until) . '.')) : '') . '</p>'
        . swpa_tds_facts_html($s, $lang)
        . '<div class="swpa-tds-title">' . $t('Shirt-Konfigurator', 'Shirt configurator') . '</div>'
        . '<div class="swpa-tds-preview"><p class="swpa-hint">' . $t('Probier Motiv und Spruch aus und sieh dir dein Shirt vorne und hinten an. Bestellt ist es erst, wenn du auf „Shirt hinzufügen“ klickst und eine Größe wählst.',
            'Try the design and the slogan and look at your shirt from the front and the back. It is only ordered once you click “Add shirt” and choose a size.') . '</p>'
        . '<div class="swpa-tds-premount"></div></div>'
        . '<div class="swpa-shirt-rows"></div>'
        . '<button type="button" class="swpa-shirt-add">+ ' . esc_html(swpa_t($lang, 'Shirt hinzufügen', 'Add shirt')) . '</button>'
        . '<template class="swpa-shirt-tpl"><div class="swpa-shirt-row swpa-shirt-row-tds">'
        . '<div class="swpa-shirt-head"><label class="swpa-field"><span>' . $t('Größe', 'Size') . ' *</span><select data-f="size" required><option value="">–</option>';
    foreach (SWPA_TDS_SIZES as $z) {
        $out .= '<option value="' . esc_attr($z) . '">' . esc_html($z) . '</option>';
    }
    $out .= '</select></label><input type="hidden" data-f="cut" value="unisex"><input type="hidden" data-f="fechter" value="1"><input type="hidden" data-f="spruch" value="3"><input type="hidden" data-f="name" value="">'
        . '<span class="swpa-shirt-price"></span>'
        . '<button type="button" class="swpa-shirt-del" title="' . $t('Entfernen', 'Remove') . '" aria-label="' . $t('Entfernen', 'Remove') . '">✕</button></div>'
        . '<div class="swpa-tds-mount"></div>'
        . '</div></template></fieldset>';
    return $out;
}

/** Material text and size table of the TdS shirt (event overrides, otherwise manufacturer defaults of the Bella+Canvas 3001). */
function swpa_tds_facts_html(array $s, string $lang): string {
    $mat = trim(swpa_t($lang, $s['material_de'] ?? '', ($s['material_en'] ?? '') ?: ($s['material_de'] ?? '')));
    if ($mat === '') {
        $mat = swpa_t($lang, 'Unisex-T-Shirt Bella+Canvas 3001, 100 % Airlume-Baumwolle (ringgesponnen, gekämmt), ca. 142 g/m², weicher Griff, Farbe Navy.',
                             'Unisex T-shirt Bella+Canvas 3001, 100% Airlume cotton (combed ring-spun), approx. 142 g/m², soft feel, colour navy.');
    }
    $tab = trim(swpa_t($lang, $s['sizes_de'] ?? '', ($s['sizes_en'] ?? '') ?: ($s['sizes_de'] ?? '')));
    if ($tab === '') {
        $tab = swpa_t($lang, 'Größe | Brustbreite (cm) | Länge (cm)', 'Size | Chest width (cm) | Length (cm)')
            . "\nXS | 42 | 68,5\nS | 45,5 | 71\nM | 51 | 73,5\nL | 56 | 76\nXL | 61 | 79\n2XL | 66 | 81,5";
    }
    $rows = array_map(fn($l) => array_map('trim', explode('|', $l)), array_filter(array_map('trim', preg_split('/\R/', $tab))));
    $h = '<div class="swpa-shirt-facts"><p class="swpa-hint"><strong>' . esc_html(swpa_t($lang, 'Material', 'Material')) . ':</strong> ' . esc_html($mat) . '</p>'
        . '<details><summary>' . esc_html(swpa_t($lang, 'Größentabelle', 'Size chart')) . '</summary><table class="swpa-sizetab"><thead><tr>';
    foreach (array_shift($rows) ?: [] as $c) {
        $h .= '<th>' . esc_html($c) . '</th>';
    }
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr>' . implode('', array_map(fn($c) => '<td>' . esc_html($c) . '</td>', $r)) . '</tr>';
    }
    return $h . '</tbody></table><p class="swpa-hint">' . esc_html(swpa_t($lang, 'Maße flach gemessen, Toleranz ca. ±2 cm.', 'Measured flat, tolerance approx. ±2 cm.')) . '</p></details></div>';
}

function swpa_rest_register(WP_REST_Request $req) {
    $in = $req->get_json_params() ?: $req->get_body_params();
    $lang = swpa_lang($in['lang'] ?? 'de');
    if (!empty($in['website'])) {                                  // honeypot
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => 'spam']], 400);
    }
    $key = 'swpa_rl_' . swpa_ip_key();                           // max. 10 successful registrations per hour and connection
    $n = (int) get_transient($key);
    if ($n >= 10 && !current_user_can(SWPA_CAP)) {
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => swpa_t($lang,
            'Zu viele Anmeldungen von diesem Anschluss. Bitte später erneut versuchen oder uns schreiben.',
            'Too many registrations from this connection. Please try again later or contact us.')]], 429);
    }
    $cfg = swpa_event_by_slug((string) ($in['event'] ?? ''));
    if (!$cfg) {
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => 'Event?']], 404);
    }
    if (swpa_event_state($cfg) !== 'open' && !current_user_can(SWPA_CAP)) {
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => swpa_t($lang, 'Die Anmeldung ist nicht geöffnet.', 'Registration is not open.')]], 403);
    }
    if (!empty($in['preview']) && current_user_can(SWPA_CAP)) {         // admin preview: validate and show the mail, save nothing
        [$d, $e] = swpa_reg_validate($cfg, $in, $lang);
        if ($e) {
            return new WP_REST_Response(['ok' => false, 'errors' => $e], 422);
        }
        $total = swpa_reg_total($cfg, $d['items'], $d['discount'], $d['shirts']);
        if (isset($d['gift'])) {
            $d['gift']['consent_by'] = $d['bill_name'] ?: $d['gift']['from'];
        }
        $reg = ['id' => 0, 'event' => $cfg['id'], 'data' => $d, 'lang' => $lang, 'total' => $total, 'type' => 'participant', 'override' => '',
                'invoice' => $d['payment'] === 'transfer' && $total > 0 ? ['number' => swpa_invoice_number_example($cfg)] : null];
        [$subject, $body] = swpa_confirmation_content($cfg, $reg);
        return new WP_REST_Response(['ok' => true, 'preview' => true, 'total' => $total,
            'message' => 'VORSCHAU – nichts gespeichert, keine E-Mail verschickt. So sähe die Bestätigung an ' . $d['email'] . ' aus:',
            'mail' => "Betreff: $subject\n\n$body"], 200);
    }
    $res = swpa_reg_create($cfg, $in, $lang);
    if (!$res['ok']) {
        return new WP_REST_Response($res, 422);
    }
    set_transient($key, $n + 1, HOUR_IN_SECONDS);
    $reg = swpa_reg_get($res['id']);
    $due = (float) $res['total'] > 0;   // no invoice when there is nothing to pay
    $gift = swpa_gift($reg);
    $msg = $gift ? swpa_t($lang,
        "Danke! Das Geschenkticket für {$reg['data']['first']} {$reg['data']['last']} ist eingegangen. Du bekommst gleich eine E-Mail an {$reg['data']['email']}"
            . ($reg['invoice'] ? ' mit der Rechnung und der Ticketbestätigung zum Weitergeben.' : ' mit der Ticketbestätigung zum Weitergeben.'),
        "Thank you! The gift ticket for {$reg['data']['first']} {$reg['data']['last']} has been received. You will get an e-mail at {$reg['data']['email']}"
            . ($reg['invoice'] ? ' with the invoice and the ticket confirmation to pass on.' : ' with the ticket confirmation to pass on.'))
    : swpa_t($lang,
        "Danke, {$reg['data']['first']}! Deine Anmeldung ist eingegangen. Du bekommst gleich eine Bestätigung per E-Mail an {$reg['data']['email']}"
            . ($reg['data']['payment'] === 'transfer' && $due ? ' mit der Rechnung und den Überweisungsdaten.' : '.'),
        "Thank you, {$reg['data']['first']}! Your registration has been received. You will get a confirmation e-mail at {$reg['data']['email']}"
            . ($reg['data']['payment'] === 'transfer' && $due ? ' with the invoice and bank details.' : '.'));
    if (!$due) {
        $msg .= swpa_event_free($cfg) ? '' : ' ' . swpa_t($lang, 'Es ist nichts zu bezahlen.', 'Nothing is due.');
        $msg .= ' ' . swpa_t($lang, 'Bitte schau auch in deinem Spam-Ordner nach – manchmal landet unsere Mail dort.',
                                    'Please also check your spam folder – our e-mail sometimes ends up there.');
    } else {
        $msg .= ' ' . swpa_t($lang, 'Betrag: ', 'Amount: ') . swpa_money((float) $res['total'], $lang);
        $msg .= ' ' . ($gift ? swpa_t($lang, 'Bitte schau auch in deinem Spam-Ordner nach – manchmal landet unsere Mail dort.',
                                             'Please also check your spam folder – our e-mail sometimes ends up there.')
            : swpa_t($lang, 'Bitte schau auch in deinem Spam-Ordner nach – manchmal landet unsere Mail dort. Dort findest du die Rechnung als PDF.',
                            'Please also check your spam folder – our e-mail sometimes ends up there. It contains the invoice as a PDF.'));
    }
    $gc = swpa_girocode_for_reg($reg);
    $out = ['ok' => true, 'message' => $msg, 'invoice' => $res['invoice'], 'total' => $res['total'], 'girocode' => $gc ? swpa_girocode_response($gc, $lang) : null];
    if ($gift) {   // two separate documents, each with its own link
        $out['downloads'] = [['url' => swpa_doc_url('gift', (int) $res['id']), 'label' => swpa_t($lang, 'Ticketbestätigung ohne Preis (PDF) herunterladen', 'Download ticket confirmation without price (PDF)')]];
        if ($reg['invoice']) {
            array_unshift($out['downloads'], ['url' => swpa_doc_url('invoice', (int) $res['id']), 'label' => swpa_t($lang, 'Rechnung (PDF) herunterladen', 'Download invoice (PDF)')]);
        }
    } else {
        $out['download'] = $reg['invoice'] ? swpa_download_url((int) $res['id']) : '';
        $out['download_label'] = swpa_t($lang, 'Anmeldebestätigung und Rechnung als PDF herunterladen', 'Download registration confirmation and invoice as PDF');
    }
    return new WP_REST_Response($out, 200);
}

/** Signed link to the confirmation + invoice PDF of a registration (shown after submitting; the token cannot be guessed). */
function swpa_download_url(int $id): string {
    return add_query_arg(['action' => 'swpa_download', 'id' => $id, 't' => hash_hmac('sha256', "swpa-dl|$id", wp_salt('auth'))], admin_url('admin-post.php'));
}

function swpa_download_pdf(): void {
    $id = (int) ($_GET['id'] ?? 0);
    $t = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    $doc = is_string($_GET['doc'] ?? null) ? $_GET['doc'] : '';   // '' = confirmation + invoice, gifts: 'invoice' or 'gift'
    $pdf = null;
    if ($id && in_array($doc, ['', 'invoice', 'gift'], true)
        && hash_equals($doc === '' ? hash_hmac('sha256', "swpa-dl|$id", wp_salt('auth')) : swpa_doc_token($doc, $id), $t)) {
        $reg = swpa_reg_get($id);
        // a gift has no combined document: its two parts are only available separately
        $pdf = $doc === 'gift' ? swpa_gift_pdf($id) : ($reg && $doc === '' && swpa_gift($reg) ? null : swpa_invoice_pdf($id, $doc === ''));
    }
    if ($pdf === null) {
        wp_die('Link ungültig / invalid link.', '', ['response' => 404]);
    }
    $name = $doc === 'gift' ? swpa_gift_filename($reg)
        : ($doc === 'invoice' ? swpa_t($reg['lang'], 'Rechnung-', 'Invoice-') : swpa_t($reg['lang'], 'Anmeldebestaetigung-und-Rechnung-', 'Registration-confirmation-and-invoice-'))
            . sanitize_file_name($reg['invoice']['number']) . '.pdf';
    nocache_headers();
    header('X-Robots-Tag: noindex');
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}
add_action('admin_post_nopriv_swpa_download', 'swpa_download_pdf');
add_action('admin_post_swpa_download', 'swpa_download_pdf');

/** Admin preview of the form without a page: /?swpa_preview=<slug>&lang=de|en (theme styles, nothing is saved). */
function swpa_preview_url(string $slug, string $lang = 'de'): string {
    return add_query_arg(['swpa_preview' => $slug, 'lang' => $lang], home_url('/'));
}

add_action('template_redirect', function () {
    if (!isset($_GET['swpa_preview'])) {
        return;
    }
    if (!is_user_logged_in()) {
        auth_redirect();
    }
    if (!current_user_can(SWPA_CAP)) {
        wp_die('Keine Berechtigung.', 403);
    }
    $slug = sanitize_title(wp_unslash((string) $_GET['swpa_preview']));
    $lang = swpa_lang($_GET['lang'] ?? 'de');
    $cfg = swpa_event_by_slug($slug);
    $form = swpa_shortcode(['event' => $slug, 'lang' => $lang, 'preview' => '1']);   // before wp_head so the assets are enqueued
    nocache_headers();
    header('X-Robots-Tag: noindex');
    $other = swpa_preview_url($slug, $lang === 'de' ? 'en' : 'de');
    echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">';
    wp_head();
    echo '</head><body class="swpa-preview-page"><main style="max-width:900px;margin:2rem auto;padding:0 1rem">'
        . '<p><a href="' . esc_url(admin_url('admin.php?page=swpa-events')) . '">← Zurück zu den Events</a> · '
        . '<a href="' . esc_url($other) . '">' . ($lang === 'de' ? 'English version' : 'Deutsche Version') . '</a></p>'
        . '<h1>' . esc_html($cfg ? swpa_t($lang, $cfg['title_de'], $cfg['title_en']) : $slug) . '</h1>' . $form . '</main>';
    wp_footer();
    echo '</body></html>';
    exit;
});
