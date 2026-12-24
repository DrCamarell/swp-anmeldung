<?php
/* Events: post type swpa_event, configuration in post meta _swpa_cfg (array). */

defined('ABSPATH') || exit;

add_action('init', 'swpa_register_types');

function swpa_register_types(): void {
    $common = ['public' => false, 'show_ui' => false, 'show_in_rest' => false, 'rewrite' => false,
               'query_var' => false, 'exclude_from_search' => true, 'supports' => ['title']];
    register_post_type('swpa_event', $common + ['label' => 'Events']);
    register_post_type('swpa_reg', $common + ['label' => 'Anmeldungen']);
}

/** Template for a new event (structure of a TdS weekend, texts from the 2026 form). Prices are placeholders. */
function swpa_event_template(): array {
    $sa = swpa_key();
    $so = swpa_key();
    // ddhf/liga: a tournament counts for the DDHF ranking / HEMA Ratings resp. the TdS league (decides which transfer consents are needed)
    $it = fn($group, $day, $de, $en, $price, $cap = 0, $women = false, $help_de = '', $help_en = '', $ddhf = true, $liga = true) =>
        ['key' => swpa_key(), 'group' => $group, 'day' => $day, 'de' => $de, 'en' => $en, 'price' => $price, 'cap' => $cap, 'women' => $women,
         'help_de' => $help_de, 'help_en' => $help_en, 'help_url_de' => '', 'help_url_en' => '', 'ddhf' => $ddhf, 'liga' => $liga];
    $opt = fn(...$o) => array_map(fn($x) => ['key' => swpa_key(), 'de' => $x[0], 'en' => $x[1]], $o);
    return [
        'slug'     => '',
        'abbr'     => '',   // event abbreviation in invoice numbers (e.g. TDS -> SWP-TDS2027-001)
        'title_de' => '', 'title_en' => '',
        'open'     => '', 'close' => '',
        'end'      => '',   // last event day (Y-m-d), basis for the retention period of registration data
        'active'   => false,
        'info_de'  => '', 'info_en' => '',
        'days'     => [['key' => $sa, 'de' => 'Samstag', 'en' => 'Saturday'], ['key' => $so, 'de' => 'Sonntag', 'en' => 'Sunday']],
        // ticket price by number of participation days (tournament and/or workshop): [1 day, 2 days, ...]; empty = item prices only
        'day_prices' => [40, 60],
        // workshop only (no tournament): this percentage of the day ticket price
        'workshop_pct' => 50,
        'workshop_price' => 30,   // workshop only (no tournament): fixed ticket price ('' = percentage of the day ticket)
        'workshop_combo' => 50,   // tournament on one day + workshop on a day without tournament: ticket price ('' = normal day prices)
        // discount codes: code, label, percent and/or amount off, covered extras (buffet, rental, other, shirts), ticket type, max. uses (0 = unlimited)
        'codes'    => [],
        'items'    => [
            // Saturday: rapier, sidesword beginners (nylon swords provided), workshops
            $it('tournament', $sa, 'Rapier Offen', 'Rapier Open', 0),
            $it('tournament', $sa, 'Rapier Damen+', 'Rapier Women+', 0, 0, true),
            $it('tournament', $sa, 'Seitschwert Anfänger (Nylonschwerter werden gestellt)', 'Sidesword Beginners (nylon swords provided)', 0, 0, false,
                'Nur für Anfänger*innen: weniger als 2 Jahre Fechterfahrung und höchstens 1 Turnier bisher.',
                'Beginners only: less than 2 years of fencing experience and at most 1 tournament so far.', false),
            $it('workshop', $sa, 'Workshop 1 (Samstag)', 'Workshop 1 (Saturday)', 0),
            $it('workshop', $sa, 'Workshop 2 (Samstag)', 'Workshop 2 (Saturday)', 0),
            // Sunday: sidesword open/women+, Spada a la Bolognese (companion weapons, nylon provided)
            $it('tournament', $so, 'Seitschwert Offen', 'Sidesword Open', 0),
            $it('tournament', $so, 'Seitschwert Damen+', 'Sidesword Women+', 0, 0, true),
            $it('tournament', $so, 'Spada a la Bolognese – Begleitwaffen (Nylonwaffen werden gestellt)', 'Spada a la Bolognese – companion weapons (nylon weapons provided)', 0, 0, false, '', '', false),
            $it('buffet', $sa, 'Mittagsbuffet Samstag', 'Lunch buffet Saturday', 15),
            $it('buffet', $so, 'Mittagsbuffet Sonntag', 'Lunch buffet Sunday', 15),
            $it('other', $sa, 'Besucher*in Samstag (ohne Turnier/Workshop)', 'Spectator Saturday (no tournament/workshop)', 0),
            $it('other', $so, 'Besucher*in Sonntag (ohne Turnier/Workshop)', 'Spectator Sunday (no tournament/workshop)', 0),
        ],
        'ddhf_label_de' => 'DDHF-Ranglisten-Kategorie',
        'ddhf_label_en' => 'DDHF ranking category',
        'ddhf_help_de' => 'Laut DDHF-Regeln wählst du, in welcher Kategorie du in der Rangliste gezählt wirst; das gilt ab dem ersten Turnier für die ganze Saison. Die Wahl schränkt nicht ein, in welchen Kategorien du startest. Ergebnisse kommen nur in die DDHF-Rangliste, wenn dein Verein im DDHF ist.',
        'ddhf_help_en' => 'Under DDHF rules you choose the category you are ranked in; it applies from your first tournament for the whole season. It does not limit the categories you compete in. Results only enter the DDHF ranking if your club is a DDHF member.',
        'ddhf'     => [],   // no options = the field is not shown (PO 09.12.2026: DDHF ranking category not needed)
        'questions' => [
            ['key' => swpa_key(), 'required' => true, 'de' => 'Teilnahme am Gemeinschaftsabend am Samstag', 'en' => 'Joining the joint dinner on Saturday',
             'help_de' => 'Abhängig von Interesse und Verfügbarkeit von Locations.', 'help_en' => 'Depending on interest and location availability.',
             'options' => $opt(['Ja', 'Yes'], ['Vielleicht', 'Maybe'], ['Nein', 'No'])],
            ['key' => swpa_key(), 'required' => true, 'de' => 'Würdest du Kampfrichten? (mit finanzieller Belohnung)', 'en' => 'Would you act as a judge? (paid)',
             'help_de' => 'Mit einer vom DDHF anerkannten KaRi-Lizenz wirst du entsprechend eingeteilt, ohne Lizenz je nach Erfahrung als Seiten- oder Punktrichter*in. Wir melden uns mit Details.',
             'help_en' => 'With a judging licence recognised by the DDHF you are assigned accordingly; without one, as side or point judge depending on experience. We will contact you with details.',
             'options' => $opt(['Ja, mit KaRi-Lizenz', 'Yes, with judging licence'], ['Ja, ohne Lizenz', 'Yes, without licence'], ['Nein', 'No'])],
        ],
        // type 'check' = checkbox (required or optional), 'yesno' = must actively choose yes or no
        'consents' => [
            // results transfer as in the DDHF Teilnahmedokument v5: acknowledgement (required) + opt-outs (optional)
            ['key' => 'ddhfhr', 'type' => 'check', 'required' => true, 'when' => 'ddhf', 'url' => 'https://ddhf.de/wp-content/uploads/2024/12/DDHF-Teilnahmedokument_v5.pdf',
             'de' => 'Weitergabe an DDHF und HEMA Ratings: Ich nehme zur Kenntnis, dass meine Turnierergebnisse sowie mein Name, meine Nationalität und meine Vereinszugehörigkeit an den DDHF und an HEMA Ratings (www.hemaratings.com) übermittelt werden; HEMA Ratings verarbeitet sie gemäß seiner Datenschutzrichtlinie. Die Organisatoren prüfen die Daten vor der Veröffentlichung auf Richtigkeit. In die DDHF-Rangliste kommen meine Ergebnisse nur, wenn der angegebene Verein Mitglied im DDHF ist. Die Ergebnisse dürfen vom Veranstalter, den teilnehmenden Vereinen und dem DDHF veröffentlicht werden (Websites, soziale Medien).',
             'en' => 'Transfer to the DDHF and HEMA Ratings: I acknowledge that my tournament results together with my name, nationality and club are sent to the DDHF and to HEMA Ratings (www.hemaratings.com), which processes them under its own privacy policy. The organisers check the data for accuracy before publication. My results only enter the DDHF ranking if the club I state is a DDHF member. The results may be published by the organiser, the participating clubs and the DDHF (websites, social media).'],
            ['key' => 'hranon', 'type' => 'check', 'required' => false, 'when' => 'ddhf', 'url' => '',
             'de' => 'Optional: Ich wünsche die Anonymisierung meines Profils bei HEMA Ratings. Der Veranstalter stellt dafür einen Antrag bei HEMA Ratings, der auch bereits gespeicherte Daten umfasst; die Anonymisierung selbst kann er nicht durchführen oder überprüfen.',
             'en' => 'Optional: I request the anonymisation of my profile on HEMA Ratings. The organiser will submit a request to HEMA Ratings, also covering data already stored there; the organiser cannot carry out or verify the anonymisation itself.'],
            ['key' => 'liga', 'type' => 'check', 'required' => true, 'when' => 'liga', 'url' => '',
             'de' => 'Weitergabe an die TdS-Liga: Ich nehme zur Kenntnis, dass meine Turnierergebnisse sowie mein Name, meine Nationalität und meine Vereinszugehörigkeit an die TdS-Liga (La Lega del Torneo di Spada) übermittelt und in der Liga-Rangliste auf schildwache-potsdam.de veröffentlicht werden. Die TdS-Liga wertet die Ergebnisse des Torneo di Spada und seiner internationalen Partnerturniere gemeinsam aus; verantwortlich ist Schildwache Potsdam e.V.',
             'en' => 'Transfer to the TdS league: I acknowledge that my tournament results together with my name, nationality and club are passed on to the TdS league (La Lega del Torneo di Spada) and published in the league ranking on schildwache-potsdam.de. The TdS league ranks the results of the Torneo di Spada and its international partner tournaments together; Schildwache Potsdam e.V. is responsible.'],
            ['key' => 'ligaanon', 'type' => 'check', 'required' => false, 'when' => 'liga', 'url' => '',
             'de' => 'Optional: Ich wünsche, dass ich in der TdS-Liga-Rangliste anonym geführt werde (ohne Name, Nationalität und Verein). Meine Ergebnisse zählen weiter für die Wertung, weil sie auch die Platzierungen der anderen bestimmen. Die Turnierergebnisse dürfen dennoch vom Veranstalter veröffentlicht werden.',
             'en' => 'Optional: I want to be listed anonymously in the TdS league ranking (without name, nationality and club). My results still count, because they also determine the placings of the others. The tournament results may still be published by the organiser.'],
            // liability only for intent/gross negligence, statutory liability for injuries: a blanket exclusion would be void (§ 309 Nr. 7 BGB)
            ['key' => 'haftung', 'type' => 'check', 'required' => true, 'url' => '',
             'de' => 'Haftung und Teilnahme auf eigene Gefahr: Mir ist bekannt, dass historisches Fechten mit Verletzungsrisiken verbunden ist. Wenn ich an Turnieren oder Workshops teilnehme, bestätige ich, dass ich mindestens 18 Jahre alt und körperlich dazu in der Lage bin, und nehme auf eigene Gefahr teil. Schildwache Potsdam e.V. und seine Helfer*innen haften nur für Vorsatz und grobe Fahrlässigkeit. Für Schäden aus der Verletzung des Lebens, des Körpers oder der Gesundheit und bei der Verletzung wesentlicher Vertragspflichten bleibt es bei der gesetzlichen Haftung.',
             'en' => 'Liability and participation at your own risk: I am aware that historical fencing involves a risk of injury. If I take part in tournaments or workshops, I confirm that I am at least 18 years old and physically fit to do so, and I take part at my own risk. Schildwache Potsdam e.V. and its helpers are only liable for intent and gross negligence. Statutory liability remains unaffected for damage arising from injury to life, body or health and for the breach of essential contractual obligations.'],
            ['key' => 'coc', 'type' => 'check', 'required' => true, 'url' => '',
             'de' => 'Ich habe den Code of Conduct gelesen und verstanden und halte ihn während der gesamten Veranstaltung ein. Diskriminierendes, belästigendes oder respektloses Verhalten kann zum sofortigen Ausschluss ohne Rückerstattung führen.',
             'en' => 'I have read and understood the Code of Conduct and will follow it at all times during the event. Discriminatory, harassing or disrespectful behaviour may lead to immediate exclusion without refund.'],
            ['key' => 'photos', 'type' => 'yesno', 'required' => true, 'url' => '',
             'de' => 'Foto- und Videoeinwilligung: Bei der Veranstaltung wird fotografiert und gefilmt. Wer Nein wählt, wird nicht gezielt abgebildet und nicht veröffentlicht; auf Übersichtsaufnahmen kann man trotzdem zu sehen sein. Mit Ja willige ich ein, dass Schildwache Potsdam e.V. Fotos und Videos von mir für Presse- und Öffentlichkeitsarbeit (Website, Drucksachen, soziale Medien) verwenden darf. Die Einwilligung kann ich jederzeit schriftlich widerrufen.',
             'en' => 'Photo and video consent: photos and videos are taken during the event. If you choose no, you will not be photographed on purpose and not published; you may still appear in overview shots. By choosing yes I agree that Schildwache Potsdam e.V. may use photos and videos of me for press and public relations (website, print, social media). I can withdraw my consent in writing at any time.'],
            ['key' => 'storno', 'type' => 'check', 'required' => true, 'url' => '',
             'de' => 'Ich akzeptiere die Stornobedingungen: volle Rückerstattung bis 2 Wochen vor der Veranstaltung, danach keine Rückerstattung.',
             'en' => 'I accept the cancellation terms: full refund up to 2 weeks before the event, no refund afterwards.'],
            ['key' => 'privacy', 'type' => 'check', 'required' => true, 'url' => '',
             'de' => 'Ich stimme zu, dass meine Daten für die Veranstaltungsplanung verwendet werden und ich per E-Mail über Updates informiert werde (kein Spam, versprochen).',
             'en' => 'I agree that my data is used for planning the event and that I am contacted by e-mail about updates (no spam, we promise).'],
        ],
        'hr_ask' => true,   // ask for the HEMA Ratings ID
        'gift' => false,   // offer gift tickets (checkbox "this is a gift" in the form)
        'gift_hint_de' => '', 'gift_hint_en' => '',   // hint on the gift confirmation; empty = default text (gift.php)
        'emergency' => true,   // ask for an emergency contact (with tournament/workshop)
        'emergency_optional' => true,   // the emergency contact may be left empty (if filled in, name and a valid phone number are needed)
        'shirt'    => ['module' => 'tds'] + swpa_shirt_defaults(),
        'payments' => ['transfer', 'cash'],
        'cash_rule' => 'noshirt',   // free | noshirt (cash not with a shirt) | code (cash only with a code)
        'cash_codes' => [],
        'type_caps' => [],   // max. active tickets per ticket type (type key => n), empty = unlimited
        'rank_fee' => 0,   // ranking fee for DDHF tournaments (0 = off), set per event
        'rank_mode' => 'each',
        'rank_de' => 'Ranglistenpauschale (DDHF)', 'rank_en' => 'Ranking fee (DDHF)',
        'rank_help_de' => 'Für Turniere, die in die DDHF-Rangliste eingehen, erheben wir eine Ranglistenpauschale. Sie wird zum Preis addiert und nicht rabattiert.',
        'rank_help_en' => 'For tournaments that count for the DDHF ranking we charge a ranking fee. It is added to the price and not discounted.',
        'pay_days' => 14,
        'privacy_url' => '',
    ];
}

function swpa_event_cfg(int $id): ?array {
    $p = get_post($id);
    if (!$p || $p->post_type !== 'swpa_event') {
        return null;
    }
    $cfg = get_post_meta($id, '_swpa_cfg', true);
    $cfg = is_array($cfg) ? $cfg : swpa_event_template();
    $cfg['id'] = $id;
    $cfg['title_de'] = $cfg['title_de'] ?: $p->post_title;
    // events saved before consents had a condition: the transfer consents of the template only apply with a matching tournament
    foreach ($cfg['consents'] ?? [] as $i => $c) {
        if (!isset($c['when'])) {
            $cfg['consents'][$i]['when'] = SWPA_CONSENT_WHEN_DEFAULT[$c['key'] ?? ''] ?? '';
        }
    }
    return $cfg;
}

/** Condition of a consent: '' always, 'tournament' with any tournament, 'ddhf' / 'liga' with a tournament that counts for it. */
const SWPA_CONSENT_WHEN = ['' => 'immer', 'tournament' => 'bei Turnier', 'ddhf' => 'bei DDHF/HR-Turnier', 'liga' => 'bei TdS-Liga-Turnier'];
const SWPA_CONSENT_WHEN_DEFAULT = ['ddhfhr' => 'ddhf', 'hranon' => 'ddhf', 'liga' => 'liga', 'ligaanon' => 'liga'];

/** Does a tournament item count for the DDHF/HEMA Ratings ('ddhf') or the TdS league ('liga')? Missing flag = yes. */
function swpa_item_counts_for(array $it, string $what): bool {
    return ($it['group'] ?? '') === 'tournament' && ($it[$what] ?? true);
}

/** Ranking fee of a selection: [number of charged units, amount]. Charged for DDHF tournaments (each, or once per registration); a code with 'rank_waive' waives it. */
function swpa_rank_fee(array $cfg, array $items, ?array $disc = null): array {
    $fee = empty($disc['rank_waive']) ? (float) ($cfg['rank_fee'] ?? 0) : 0.0;
    $n = 0;
    foreach ($items as $k) {
        $it = swpa_item($cfg, (string) $k);
        if ($fee > 0 && $it && swpa_item_counts_for($it, 'ddhf')) {
            $n++;
        }
    }
    if (($cfg['rank_mode'] ?? 'each') === 'once') {
        $n = min(1, $n);
    }
    return [$n, round($n * $fee, 2)];
}

/** Is a consent relevant for a selection of items (see SWPA_CONSENT_WHEN)? */
function swpa_consent_relevant(array $cfg, array $c, array $items): bool {
    $when = (string) ($c['when'] ?? '');
    if ($when === '') {
        return true;
    }
    foreach ($items as $k) {
        $it = swpa_item($cfg, (string) $k);
        if ($it && ($when === 'tournament' ? $it['group'] === 'tournament' : swpa_item_counts_for($it, $when))) {
            return true;
        }
    }
    return false;
}

function swpa_event_by_slug(string $slug): ?array {
    $ids = get_posts(['post_type' => 'swpa_event', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids',
                      'meta_key' => '_swpa_slug', 'meta_value' => sanitize_title($slug)]);
    return $ids ? swpa_event_cfg((int) $ids[0]) : null;
}

function swpa_event_list(): array {
    $ids = get_posts(['post_type' => 'swpa_event', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids',
                      'orderby' => 'date', 'order' => 'DESC']);
    return array_values(array_filter(array_map('swpa_event_cfg', $ids)));
}

/** Optional event shirt: off by default; prices are placeholders to be set in the event editor. */
function swpa_shirt_defaults(): array {
    return [
        'on' => false,
        'module' => '',          // '' = generic shirt (cut, size, free text); 'tds' = TdS shirt (unisex navy, fencers, slogan, name – assets/tds-shirt)
        'de' => 'Event-Shirt', 'en' => 'Event shirt',
        'info_de' => '', 'info_en' => '',
        'sizes_de' => '', 'sizes_en' => '',        // size table (plain text, one size per line); empty = default for Bella+Canvas 3001
        'material_de' => '', 'material_en' => '',  // material description; empty = default
        'price' => 0.0,          // per shirt
        'name_price' => 0.0,     // surcharge for a name/text on the back (0 = free)
        'name_max' => 15,        // max. characters of the text
        'max' => 5,              // shirts per registration
        'until' => '',           // last order day (Y-m-d); '' = last event day minus 14 days
        'cuts' => [
            ['key' => 'unisex', 'de' => 'Unisex', 'en' => 'Unisex', 'sizes' => ['XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL']],
            ['key' => 'fitted', 'de' => 'Tailliert', 'en' => 'Fitted', 'sizes' => ['XS', 'S', 'M', 'L', 'XL', 'XXL']],
        ],
        'img_front' => 0, 'img_back' => 0,   // mockup images (media library)
        // live preview of the text on the back mockup: centre position and font size in % of the image width/height, colour
        'text_x' => 50, 'text_y' => 22, 'text_size' => 8, 'text_color' => '#ffffff',
    ];
}

/** Shirt settings of an event, completed with the defaults (events saved before the shirt existed). */
function swpa_shirt_cfg(array $cfg): array {
    $s = array_replace(swpa_shirt_defaults(), (array) ($cfg['shirt'] ?? []));
    if (!array_key_exists('module', (array) ($cfg['shirt'] ?? []))) {
        $s['module'] = 'tds';   // events saved before the module existed (shirt was never offered there): TdS shirt
    }
    $s['module'] = $s['module'] === 'tds' ? 'tds' : '';
    if ($s['module'] === 'tds') {
        // unisex only, sizes fixed by the module; the name is part of the slogan (no surcharge)
        $s['cuts'] = [['key' => 'unisex', 'de' => 'Unisex', 'en' => 'Unisex', 'sizes' => SWPA_TDS_SIZES]];
        $s['name_price'] = 0.0;
        $s['name_max'] = SWPA_TDS_NAME_MAX;
    }
    $s['cuts'] = array_values(array_filter((array) $s['cuts'], fn($c) => !empty($c['key']) && !empty($c['sizes'])));
    return $s;
}

/** Last moment shirts can be ordered (site time, 23:59:59 of the order day). 0 = no limit known. */
function swpa_shirt_until_ts(array $cfg): int {
    $s = swpa_shirt_cfg($cfg);
    if ($s['until'] !== '') {
        return swpa_local_ts($s['until'] . 'T23:59') + 59;
    }
    if (!empty($cfg['end'])) {
        return swpa_local_ts(wp_date('Y-m-d', swpa_local_ts($cfg['end'] . 'T12:00') - 14 * DAY_IN_SECONDS) . 'T23:59') + 59;
    }
    return 0;
}

/** Event without any cost (no ticket prices, ranking fee or priced shirts): minimal form (name, e-mail, club, items, consents), no billing address, payment, nationality, ranking category, HEMA Ratings ID or emergency contact. */
function swpa_event_free(array $cfg): bool {
    if (!empty($cfg['day_prices']) && max(array_map('floatval', (array) $cfg['day_prices'])) > 0) {
        return false;
    }
    if ((float) ($cfg['rank_fee'] ?? 0) > 0) {
        return false;
    }
    foreach ((array) ($cfg['items'] ?? []) as $it) {
        if ((float) ($it['price'] ?? 0) > 0) {
            return false;
        }
    }
    $s = swpa_shirt_cfg($cfg);
    return !($s['on'] && $s['cuts'] && ((float) $s['price'] > 0 || (float) $s['name_price'] > 0));
}

/** Can shirts be ordered in the public form right now? */
function swpa_shirt_open(array $cfg): bool {
    $s = swpa_shirt_cfg($cfg);
    $until = swpa_shirt_until_ts($cfg);
    return $s['on'] && $s['cuts'] && (!$until || time() <= $until);
}

function swpa_shirt_cut(array $cfg, string $key): ?array {
    foreach (swpa_shirt_cfg($cfg)['cuts'] as $c) {
        if ($c['key'] === $key) {
            return $c;
        }
    }
    return null;
}

/** Price of one shirt (with surcharge if it has a text). */
function swpa_shirt_price(array $cfg, array $shirt): float {
    $s = swpa_shirt_cfg($cfg);
    if ($s['module'] === 'tds') {
        return round((float) $s['price'], 2);
    }
    return round((float) $s['price'] + (trim((string) ($shirt['name'] ?? '')) !== '' ? (float) $s['name_price'] : 0), 2);
}

/** Label of one shirt for invoice, mails and lists, e.g. "Event-Shirt Unisex, Gr. M, Name: „Erika“". */
function swpa_shirt_label(array $cfg, array $shirt, string $lang): string {
    $s = swpa_shirt_cfg($cfg);
    if ($s['module'] === 'tds') {
        return swpa_t($lang, $s['de'], $s['en'] !== '' ? $s['en'] : $s['de']) . ' Navy, ' . swpa_t($lang, 'Gr. ', 'size ') . ($shirt['size'] ?? '') . ', ' . swpa_tds_describe($shirt, $lang);
    }
    $cut = swpa_shirt_cut($cfg, (string) ($shirt['cut'] ?? ''));
    $l = swpa_t($lang, $s['de'], $s['en'] !== '' ? $s['en'] : $s['de'])
        . ($cut ? ' ' . swpa_t($lang, $cut['de'], $cut['en'] !== '' ? $cut['en'] : $cut['de']) : '')
        . ', ' . swpa_t($lang, 'Gr. ', 'size ') . ($shirt['size'] ?? '');
    $name = trim((string) ($shirt['name'] ?? ''));
    return $name !== '' ? $l . ', ' . swpa_t($lang, 'Aufdruck: „', 'print: “') . $name . swpa_t($lang, '“', '”') : $l;
}

/** 'open', 'before', 'after' or 'inactive'. Test mode opens the form only for admins; everyone else sees the normal state. */
function swpa_event_state(array $cfg): string {
    if (empty($cfg['active'])) {
        return 'inactive';
    }
    if (!empty($cfg['test']) && current_user_can(SWPA_CAP)) {
        return 'open';
    }
    if (!empty($cfg['force_open'])) {
        return 'open';   // switched on by hand: registration period is ignored
    }
    $now = time();
    $o = swpa_local_ts((string) $cfg['open']);
    $c = swpa_local_ts((string) $cfg['close']);
    if ($o && $now < $o) {
        return 'before';
    }
    if ($c && $now > $c) {
        return 'after';
    }
    return 'open';
}

/** Months registration data is kept after the event (privacy notice: 12 months, invoices excepted). */
const SWPA_RETENTION_MONTHS = 12;

/** End of the event (last day 23:59:59, site time zone); falls back to the registration close. 0 = unknown. */
function swpa_event_end_ts(array $cfg): int {
    if (!empty($cfg['end'])) {
        return swpa_local_ts($cfg['end'] . 'T23:59') + 59;
    }
    return swpa_local_ts((string) ($cfg['close'] ?? ''));
}

/** From when registration data must be deleted (end + retention). 0 = unknown. */
function swpa_event_purge_due_ts(array $cfg): int {
    $end = swpa_event_end_ts($cfg);
    if (!$end) {
        return 0;
    }
    return (new DateTimeImmutable('@' . $end))->setTimezone(wp_timezone())->modify('+' . SWPA_RETENTION_MONTHS . ' months')->getTimestamp();
}

/** Does the event ask for an emergency contact? On for events saved before 0.2.2. */
function swpa_emergency_optional(array $cfg): bool {
    return (bool) ($cfg['emergency_optional'] ?? true);
}

/** Does the form ask for the HEMA Ratings ID? Only if the event has a tournament that counts for DDHF/HEMA Ratings (and the switch is on; on for events saved before 0.3.4). Independent of the price. */
function swpa_event_hr_ask(array $cfg): bool {
    if (!($cfg['hr_ask'] ?? true)) {
        return false;
    }
    foreach ((array) ($cfg['items'] ?? []) as $it) {
        if (swpa_item_counts_for((array) $it, 'ddhf')) {
            return true;
        }
    }
    return false;
}

function swpa_event_emergency(array $cfg): bool {
    return !swpa_event_free($cfg) && (bool) ($cfg['emergency'] ?? true);   // free event: minimal form
}

/** Replace the consents of an event with those of the current template (keys as in the template). */
function swpa_event_consents_from_template(int $id): bool {
    $cfg = swpa_event_cfg($id);
    if (!$cfg) {
        return false;
    }
    $cfg['consents'] = swpa_event_template()['consents'];
    return (bool) swpa_event_store($id, $cfg);
}

/**
 * Replace the items (tournaments, workshops, buffet, rental, spectators) of an event with those of the current template.
 * Template days are mapped to the event's days by position. Only without registrations (they reference item keys).
 */
function swpa_event_items_from_template(int $id): string {
    $cfg = swpa_event_cfg($id);
    if (!$cfg) {
        return 'notfound';
    }
    if (swpa_reg_ids($id)) {
        return 'itemsused';
    }
    $tpl = swpa_event_template();
    $map = [];
    foreach ($tpl['days'] as $i => $d) {
        if (!isset($cfg['days'][$i])) {
            $cfg['days'][$i] = $d;
        }
        $map[$d['key']] = $cfg['days'][$i]['key'];
    }
    $cfg['items'] = array_map(fn($it) => ['day' => $map[$it['day']] ?? ''] + $it, $tpl['items']);
    return swpa_event_store($id, $cfg) ? 'items' : 'notfound';
}

function swpa_item(array $cfg, string $key): ?array {
    foreach ($cfg['items'] as $it) {
        if ($it['key'] === $key) {
            return $it;
        }
    }
    return null;
}

function swpa_day(array $cfg, string $key): ?array {
    foreach ($cfg['days'] as $d) {
        if ($d['key'] === $key) {
            return $d;
        }
    }
    return null;
}

/** Clean an event configuration coming from the backend form. */
function swpa_event_sanitize(array $raw, array $old): array {
    $txt = fn($v) => sanitize_text_field(wp_unslash((string) $v));
    $area = fn($v) => wp_kses_post(wp_unslash((string) $v));
    $key = fn($v) => preg_match('/^[a-z0-9]{2,16}$/', (string) $v) ? (string) $v : swpa_key();
    $cfg = [
        'slug'     => sanitize_title(wp_unslash((string) ($raw['slug'] ?? ''))),
        'abbr'     => substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($raw['abbr'] ?? ''))), 0, 10),
        'workshop_pct' => max(0, min(100, (int) ($raw['workshop_pct'] ?? 100))),
        'workshop_price' => trim((string) ($raw['workshop_price'] ?? '')) === '' ? '' : round(max(0, (float) str_replace(',', '.', (string) $raw['workshop_price'])), 2),
        'workshop_combo' => trim((string) ($raw['workshop_combo'] ?? '')) === '' ? '' : round(max(0, (float) str_replace(',', '.', (string) $raw['workshop_combo'])), 2),
        'codes'    => [],
        'title_de' => $txt($raw['title_de'] ?? ''), 'title_en' => $txt($raw['title_en'] ?? ''),
        'open'     => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/', (string) ($raw['open'] ?? '')) ? $raw['open'] : '',
        'close'    => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/', (string) ($raw['close'] ?? '')) ? $raw['close'] : '',
        'end'      => preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($raw['end'] ?? '')) ? $raw['end'] : '',
        'purged'   => (string) ($old['purged'] ?? ''),
        'active'   => !empty($raw['active']),
        'force_open' => !empty($raw['active']) && !empty($raw['force_open']),
        'test'     => !empty($raw['active']) && !empty($raw['test']),
        'emergency' => !empty($raw['emergency']),
        'emergency_optional' => !empty($raw['emergency_optional']),
        'hr_ask' => !empty($raw['hr_ask']),
        'gift' => !empty($raw['gift']),
        'gift_hint_de' => swpa_gift_hint_clean($raw['gift_hint_de'] ?? '', SWPA_GIFT_HINT_DE),
        'gift_hint_en' => swpa_gift_hint_clean($raw['gift_hint_en'] ?? '', SWPA_GIFT_HINT_EN),
        'info_de' => $area($raw['info_de'] ?? ''), 'info_en' => $area($raw['info_en'] ?? ''),
        'pay_days' => max(0, min(90, (int) ($raw['pay_days'] ?? 14))),
        'privacy_url' => esc_url_raw(wp_unslash((string) ($raw['privacy_url'] ?? ''))),
        'payments' => array_values(array_intersect(array_keys(SWPA_PAYMENTS), (array) ($raw['payments'] ?? []))),
        'type_caps' => swpa_type_caps_clean($raw['type_caps'] ?? []),
        'cash_rule' => in_array($raw['cash_rule'] ?? '', ['free', 'noshirt', 'code'], true) ? (string) $raw['cash_rule'] : 'noshirt',
        'rank_fee' => round(max(0, min(100, (float) str_replace(',', '.', (string) ($raw['rank_fee'] ?? 0)))), 2),
        'rank_mode' => ($raw['rank_mode'] ?? '') === 'once' ? 'once' : 'each',
        'rank_de' => $txt($raw['rank_de'] ?? '') ?: 'Ranglistenpauschale (DDHF)', 'rank_en' => $txt($raw['rank_en'] ?? '') ?: 'Ranking fee (DDHF)',
        'rank_help_de' => sanitize_textarea_field(wp_unslash((string) ($raw['rank_help_de'] ?? ''))),
        'rank_help_en' => sanitize_textarea_field(wp_unslash((string) ($raw['rank_help_en'] ?? ''))),
        'cash_codes' => array_values(array_unique(array_filter(array_map('swpa_code_norm', preg_split('/[\s,;]+/', is_array($raw['cash_codes'] ?? null) ? implode(' ', $raw['cash_codes']) : (string) wp_unslash($raw['cash_codes'] ?? '')))))),
        'days' => [], 'items' => [], 'ddhf' => [], 'consents' => [], 'questions' => [],
        'day_prices' => array_values(array_map(fn($v) => round(max(0, (float) str_replace(',', '.', trim($v))), 2),
            array_filter(explode(';', (string) ($raw['day_prices'] ?? '')), fn($v) => trim($v) !== ''))),
        'ddhf_label_de' => $txt($raw['ddhf_label_de'] ?? ''), 'ddhf_label_en' => $txt($raw['ddhf_label_en'] ?? ''),
        'ddhf_help_de' => sanitize_textarea_field(wp_unslash((string) ($raw['ddhf_help_de'] ?? ''))),
        'ddhf_help_en' => sanitize_textarea_field(wp_unslash((string) ($raw['ddhf_help_en'] ?? ''))),
    ];
    foreach ((array) ($raw['days'] ?? []) as $d) {
        if (trim((string) ($d['de'] ?? '')) !== '') {
            $cfg['days'][] = ['key' => $key($d['key'] ?? ''), 'de' => $txt($d['de']), 'en' => $txt($d['en'] ?? '')];
        }
    }
    $days = array_column($cfg['days'], 'key');
    foreach ((array) ($raw['items'] ?? []) as $it) {
        if (trim((string) ($it['de'] ?? '')) === '') {
            continue;
        }
        $cfg['items'][] = [
            'key'   => $key($it['key'] ?? ''),
            'group' => isset(SWPA_GROUPS[$it['group'] ?? '']) ? $it['group'] : 'other',
            'day'   => in_array($it['day'] ?? '', $days, true) ? $it['day'] : '',
            'de'    => $txt($it['de']), 'en' => $txt($it['en'] ?? ''),
            'price' => round(max(0, (float) str_replace(',', '.', (string) ($it['price'] ?? 0))), 2),
            'cap'   => max(0, (int) ($it['cap'] ?? 0)),
            'women' => !empty($it['women']),
            'help_de' => $txt($it['help_de'] ?? ''), 'help_en' => $txt($it['help_en'] ?? ''),
            // link per language; an old single link ('help_url') counts as the German one
            'help_url_de' => esc_url_raw(wp_unslash((string) (($it['help_url_de'] ?? '') ?: ($it['help_url'] ?? '')))),
            'help_url_en' => esc_url_raw(wp_unslash((string) ($it['help_url_en'] ?? ''))),
            'ddhf'  => !empty($it['ddhf']), 'liga' => !empty($it['liga']),
        ];
    }
    $seen = [];
    foreach ((array) ($raw['codes'] ?? []) as $c) {
        $code = swpa_code_norm((string) ($c['code'] ?? ''));
        if ($code === '' || isset($seen[$code])) {
            continue;
        }
        $seen[$code] = true;
        $cfg['codes'][] = [
            'key'    => $key($c['key'] ?? ''),
            'code'   => $code,
            'label'  => $txt($c['label'] ?? ''),
            'pct'    => max(0, min(100, (float) str_replace(',', '.', (string) ($c['pct'] ?? 0)))),
            'amount' => round(max(0, (float) str_replace(',', '.', (string) ($c['amount'] ?? 0))), 2),
            // fixed ticket price with tournament participation ('' = none): ticket costs this amount, without tournament nothing
            'fixed'  => trim((string) ($c['fixed'] ?? '')) === '' ? '' : round(max(0, (float) str_replace(',', '.', (string) $c['fixed'])), 2),
            'extras' => swpa_code_extras(['extras' => $c['extras'] ?? false]),   // covered extras: buffet, rental, other, shirts
            'rank_waive' => !empty($c['rank_waive']),   // the code also waives the ranking fee
            'type'   => isset(SWPA_TYPES[$c['type'] ?? '']) ? $c['type'] : 'participant',
            'max'    => max(0, (int) ($c['max'] ?? 0)),
        ];
    }
    foreach ((array) ($raw['ddhf'] ?? []) as $d) {
        if (trim((string) ($d['de'] ?? '')) !== '') {
            $cfg['ddhf'][] = ['key' => $key($d['key'] ?? ''), 'de' => $txt($d['de']), 'en' => $txt($d['en'] ?? '')];
        }
    }
    foreach ((array) ($raw['consents'] ?? []) as $c) {
        if (trim((string) ($c['de'] ?? '')) !== '') {
            $cfg['consents'][] = ['key' => $key($c['key'] ?? ''), 'required' => !empty($c['required']),
                                  'when' => isset(SWPA_CONSENT_WHEN[$c['when'] ?? '']) ? (string) ($c['when'] ?? '') : '',
                                  'type' => ($c['type'] ?? '') === 'yesno' ? 'yesno' : 'check',
                                  'url' => esc_url_raw(wp_unslash((string) ($c['url'] ?? ''))),   // German document (events before 0.3.7 only have this one)
                                  'url_en' => esc_url_raw(wp_unslash((string) ($c['url_en'] ?? ''))),   // English document; empty = the German link is used
                                  'de' => sanitize_textarea_field(wp_unslash((string) $c['de'])),
                                  'en' => sanitize_textarea_field(wp_unslash((string) ($c['en'] ?? '')))];
        }
    }
    foreach ((array) ($raw['questions'] ?? []) as $q) {
        if (trim((string) ($q['de'] ?? '')) === '') {
            continue;
        }
        $qkey = $key($q['key'] ?? '');
        $opts = swpa_options_from_lines((string) ($q['options'] ?? ''), swpa_question_options($old, $qkey));
        $cfg['questions'][] = ['key' => $qkey, 'required' => !empty($q['required']),
            'de' => $txt($q['de']), 'en' => $txt($q['en'] ?? ''),
            'help_de' => sanitize_textarea_field(wp_unslash((string) ($q['help_de'] ?? ''))),
            'help_en' => sanitize_textarea_field(wp_unslash((string) ($q['help_en'] ?? ''))), 'options' => $opts];
    }
    if (!$cfg['payments']) {
        $cfg['payments'] = ['transfer'];
    }
    $cfg['shirt'] = swpa_shirt_sanitize((array) ($raw['shirt'] ?? []), (array) ($raw['shirt_cuts'] ?? []), swpa_shirt_cfg($old));
    return $cfg;
}

function swpa_shirt_sanitize(array $raw, array $cuts, array $old): array {
    $area = fn($v) => sanitize_textarea_field(wp_unslash((string) $v));
    $txt = fn($v) => sanitize_text_field(wp_unslash((string) $v));
    $num = fn($v) => round(max(0, (float) str_replace(',', '.', (string) $v)), 2);
    $color = sanitize_hex_color((string) ($raw['text_color'] ?? '')) ?: '#ffffff';
    $s = [
        'on' => !empty($raw['on']),
        'module' => ($raw['module'] ?? '') === 'tds' ? 'tds' : '',
        'de' => $txt($raw['de'] ?? '') ?: 'Event-Shirt', 'en' => $txt($raw['en'] ?? ''),
        'info_de' => wp_kses_post(wp_unslash((string) ($raw['info_de'] ?? ''))), 'info_en' => wp_kses_post(wp_unslash((string) ($raw['info_en'] ?? ''))),
        'sizes_de' => $area($raw['sizes_de'] ?? ''), 'sizes_en' => $area($raw['sizes_en'] ?? ''),
        'material_de' => $area($raw['material_de'] ?? ''), 'material_en' => $area($raw['material_en'] ?? ''),
        'price' => $num($raw['price'] ?? 0), 'name_price' => $num($raw['name_price'] ?? 0),
        'name_max' => max(1, min(40, (int) ($raw['name_max'] ?? 15))),
        'max' => max(1, min(20, (int) ($raw['max'] ?? 5))),
        'until' => preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($raw['until'] ?? '')) ? $raw['until'] : '',
        'cuts' => [],
        'img_front' => absint($raw['img_front'] ?? 0), 'img_back' => absint($raw['img_back'] ?? 0),
        'text_x' => max(0, min(100, (float) str_replace(',', '.', (string) ($raw['text_x'] ?? 50)))),
        'text_y' => max(0, min(100, (float) str_replace(',', '.', (string) ($raw['text_y'] ?? 22)))),
        'text_size' => max(1, min(30, (float) str_replace(',', '.', (string) ($raw['text_size'] ?? 8)))),
        'text_color' => $color,
    ];
    foreach ($cuts as $c) {
        $de = $txt($c['de'] ?? '');
        $sizes = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim(sanitize_text_field($x)), 0, 10),
            explode(',', wp_unslash((string) ($c['sizes'] ?? '')))), fn($x) => $x !== '')));
        if ($de === '' || !$sizes) {
            continue;
        }
        $k = (string) ($c['key'] ?? '');
        $s['cuts'][] = ['key' => preg_match('/^[a-z0-9]{2,16}$/', $k) ? $k : swpa_key(), 'de' => $de, 'en' => $txt($c['en'] ?? ''), 'sizes' => $sizes];
    }
    return $s;
}

/** Discount code as typed: upper case, without spaces, A-Z 0-9 - _ only. */
function swpa_code_norm(string $code): string {
    return substr((string) preg_replace('/[^A-Z0-9_-]/', '', strtoupper($code)), 0, 32);
}

/** Cash rule of an event: free | noshirt | code (events saved before this existed: noshirt). */
function swpa_cash_rule(array $cfg): string {
    $r = (string) ($cfg['cash_rule'] ?? 'noshirt');
    return in_array($r, ['free', 'noshirt', 'code'], true) ? $r : 'noshirt';
}

/** Is cash payment allowed for this selection? A valid cash code always allows it. */
function swpa_cash_allowed(array $cfg, bool $hasShirts, string $code): bool {
    $code = swpa_code_norm($code);
    if ($code !== '' && in_array($code, (array) ($cfg['cash_codes'] ?? []), true)) {
        return true;
    }
    $rule = swpa_cash_rule($cfg);
    return $rule === 'free' || ($rule === 'noshirt' && !$hasShirts);
}

function swpa_event_code(array $cfg, string $code): ?array {
    $code = swpa_code_norm($code);
    foreach ($cfg['codes'] ?? [] as $c) {
        if ($code !== '' && $c['code'] === $code) {
            return $c;
        }
    }
    return null;
}

/** Percentage of the day ticket for workshop-only registrations (older events without the setting: 50). */
/** Fixed prices ('' = not set): workshop only / tournament + workshop on another day. */
function swpa_workshop_price(array $cfg): ?float {
    $v = $cfg['workshop_price'] ?? '';
    return $v === '' || $v === null ? null : (float) $v;
}

function swpa_workshop_combo(array $cfg): ?float {
    $v = $cfg['workshop_combo'] ?? '';
    return $v === '' || $v === null ? null : (float) $v;
}

function swpa_workshop_pct(array $cfg): float {
    return (float) ($cfg['workshop_pct'] ?? 50);
}

/** Options of a question in an (old) configuration. */
function swpa_question_options(array $cfg, string $qkey): array {
    foreach ($cfg['questions'] ?? [] as $q) {
        if ($q['key'] === $qkey) {
            return $q['options'];
        }
    }
    return [];
}

/**
 * Parse option lines "Deutsch|English" and keep existing keys so stored answers keep matching:
 * 1. same German text as an old option -> its key (also after reordering),
 * 2. remaining lines take the keys of the remaining old options in order (= renamed),
 * 3. otherwise a new key. Deleting a line and adding a new one in the same save reuses the key - acceptable.
 */
function swpa_options_from_lines(string $text, array $oldOpts): array {
    $lines = [];
    foreach (preg_split('/\R/', wp_unslash($text)) as $line) {
        [$de, $en] = array_map('trim', explode('|', $line . '|'));
        if ($de !== '') {
            $lines[] = [sanitize_text_field($de), sanitize_text_field($en)];
        }
    }
    // pass 1: same German text -> same key (also after reordering)
    $keys = [];
    $used = [];
    foreach ($lines as $i => [$de]) {
        foreach ($oldOpts as $o) {
            if ($o['de'] === $de && !isset($used[$o['key']])) {
                $keys[$i] = $o['key'];
                $used[$o['key']] = true;
                break;
            }
        }
    }
    // pass 2: remaining lines take the remaining old keys in order (= renamed answers), the rest gets new keys
    $free = array_values(array_filter(array_column($oldOpts, 'key'), fn($k) => !isset($used[$k])));
    $out = [];
    foreach ($lines as $i => [$de, $en]) {
        $out[] = ['key' => $keys[$i] ?? (array_shift($free) ?? swpa_key()), 'de' => $de, 'en' => $en];
    }
    return $out;
}

/** Create the Torneo di Spada 2027 event (inactive) if it does not exist yet. Returns its post id. */
function swpa_event_seed_tds2027(): int {
    $have = swpa_event_by_slug('tds-2027');
    if ($have) {
        return (int) $have['id'];
    }
    $cfg = swpa_event_template();
    $cfg['slug'] = 'tds-2027';
    $cfg['abbr'] = 'TDS';
    $cfg['title_de'] = 'Torneo di Spada 2027';
    $cfg['title_en'] = 'Torneo di Spada 2027';
    $cfg['open'] = '2026-12-13T20:00';
    $cfg['close'] = '2027-02-05T23:59';
    $cfg['end'] = '2027-02-07';
    $cfg['active'] = false;
    $cfg['days'][0]['de'] = 'Samstag, 6. Februar';
    $cfg['days'][0]['en'] = 'Saturday, 6 February';
    $cfg['days'][1]['de'] = 'Sonntag, 7. Februar';
    $cfg['days'][1]['en'] = 'Sunday, 7 February';
    $cfg['privacy_url'] = 'https://schildwache-potsdam.de/datenschutzhinweise#anmeldung';
    return swpa_event_store(0, $cfg);
}

/** Insert/update the event post (title, _swpa_cfg, _swpa_slug). Returns the post id (0 on error). */
function swpa_event_store(int $id, array $cfg): int {
    unset($cfg['id']);
    $title = $cfg['title_de'] !== '' ? $cfg['title_de'] : ($cfg['slug'] ?: 'Event');
    if ($id) {
        wp_update_post(['ID' => $id, 'post_title' => $title]);
    } else {
        $id = wp_insert_post(['post_type' => 'swpa_event', 'post_status' => 'publish', 'post_title' => $title]);
        if (is_wp_error($id) || !$id) {
            return 0;
        }
    }
    update_post_meta($id, '_swpa_cfg', $cfg);
    update_post_meta($id, '_swpa_slug', $cfg['slug']);
    if (function_exists('swpa_page_cache_purge')) {
        swpa_page_cache_purge();   // the form shows the event: no old static copies
    }
    return (int) $id;
}

/** Is the slug free (not used by another event)? */
function swpa_event_slug_free(string $slug, int $except = 0): bool {
    $e = swpa_event_by_slug($slug);
    return !$e || (int) $e['id'] === $except;
}

/** Copy of a configuration with fresh keys everywhere (references between days and items are kept). */
function swpa_event_fresh_keys(array $cfg): array {
    $map = [];
    $nk = function (string $k) use (&$map) {
        return $map[$k] ??= swpa_key();
    };
    foreach (['days', 'items', 'ddhf', 'questions'] as $list) {   // consent keys stay (e.g. 'privacy' is used by the form)
        foreach ($cfg[$list] ?? [] as $i => $row) {
            $cfg[$list][$i]['key'] = $nk($row['key']);
            if ($list === 'items') {
                $cfg[$list][$i]['day'] = $row['day'] !== '' ? $nk($row['day']) : '';
            }
            if ($list === 'questions') {
                foreach ($row['options'] as $j => $o) {
                    $cfg[$list][$i]['options'][$j]['key'] = swpa_key();
                }
            }
        }
    }
    return $cfg;
}
