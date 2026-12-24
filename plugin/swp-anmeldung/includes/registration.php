<?php
/* Registrations: post type swpa_reg. Validation, price calculation, storage and mails. */

defined('ABSPATH') || exit;

const SWPA_TYPES_EN = ['participant' => 'participant', 'instructor' => 'instructor', 'orga' => 'organiser', 'helper' => 'helper / judge'];

/** Validate the participant input. Returns [data, errors]. Gift fields are only taken from the public form ($backend: see swpa_reg_save_admin). */
function swpa_reg_validate(array $cfg, array $in, string $lang, bool $backend = false): array {
    $e = [];
    $t = fn($de, $en) => swpa_t($lang, $de, $en);
    $s = fn($k, $max = 120) => mb_substr(trim(sanitize_text_field((string) ($in[$k] ?? ''))), 0, $max);
    $d = [
        'first' => $s('first'), 'last' => $s('last'), 'email' => sanitize_email((string) ($in['email'] ?? '')),
        'nationality' => $s('nationality', 60), 'club' => $s('club'), 'ddhf' => $s('ddhf', 16), 'hr_id' => $s('hr_id', 12),
        'note' => mb_substr(trim(sanitize_textarea_field((string) ($in['note'] ?? ''))), 0, 1000),
        'bill_name' => $s('bill_name'), 'bill_street' => $s('bill_street'), 'bill_zip' => $s('bill_zip', 12),
        'bill_city' => $s('bill_city'), 'bill_country' => $s('bill_country', 60),
        'ec_name' => $s('ec_name'), 'ec_phone' => $s('ec_phone', 40),
        'payment' => $s('payment', 16), 'items' => [], 'answers' => [], 'consents' => [], 'discount' => null, 'shirts' => [],
    ];
    // shirts: rows without size and text are ignored (empty rows of the backend form)
    $sc = swpa_shirt_cfg($cfg);
    foreach (array_values((array) ($in['shirts'] ?? [])) as $row) {
        $row = (array) $row;
        $size = mb_substr(trim(sanitize_text_field((string) ($row['size'] ?? ''))), 0, 10);
        $name = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', sanitize_text_field((string) ($row['name'] ?? '')))), 0, (int) $sc['name_max']);
        if ($size === '' && $name === '' && ($sc['module'] !== 'tds' || (empty($row['fechter']) && empty($row['spruch'])))) {
            continue;   // empty row of the backend form
        }
        if ($sc['module'] === 'tds') {
            // TdS shirt: unisex, size, fencers, slogan, name (name only with slogan 3)
            if ($size === '' || !in_array($size, SWPA_TDS_SIZES, true)) {
                $e['shirts'] = $t('Bitte für jedes Shirt die Größe wählen.', 'Please choose the size for every shirt.');
                continue;
            }
            [$v, $err] = swpa_tds_check($row, $lang);
            if ($err !== '') {
                $e['shirts'] = $err;
                continue;
            }
            $d['shirts'][] = ['cut' => 'unisex', 'size' => $size, 'fechter' => $v['fechter'], 'spruch' => $v['spruch'], 'name' => $v['name']];
            continue;
        }
        $cut = swpa_shirt_cut($cfg, (string) ($row['cut'] ?? ''));
        if (!$cut || !in_array($size, $cut['sizes'], true)) {
            $e['shirts'] = $t('Bitte für jedes Shirt Schnitt und Größe wählen.', 'Please choose cut and size for every shirt.');
            continue;
        }
        $d['shirts'][] = ['cut' => $cut['key'], 'size' => $size, 'name' => $name];
    }
    if (count($d['shirts']) > (int) $sc['max']) {
        $e['shirts'] = $t("Höchstens {$sc['max']} Shirts pro Anmeldung.", "At most {$sc['max']} shirts per registration.");
    }
    if ($d['shirts'] && !swpa_shirt_open($cfg)) {
        $e['shirts_closed'] = $t('Shirts können nicht mehr bestellt werden.', 'Shirts can no longer be ordered.');
    }
    $code = swpa_code_norm((string) ($in['code'] ?? ''));
    if ($code !== '') {
        $c = swpa_event_code($cfg, $code);
        if ($c) {
            $d['discount'] = array_intersect_key($c, array_flip(['code', 'label', 'pct', 'amount', 'fixed', 'extras', 'rank_waive', 'type', 'max']));
        } else {
            $e['code'] = $t('Der Rabattcode ist ungültig.', 'The discount code is not valid.');
        }
    }
    foreach (['first' => ['Vorname', 'First name'], 'last' => ['Nachname', 'Last name'], 'nationality' => ['Nationalität', 'Nationality'],
              'club' => ['Verein', 'Club'], 'bill_name' => ['Rechnungsname', 'Billing name'], 'bill_street' => ['Straße', 'Street'],
              'bill_zip' => ['PLZ', 'Postcode'], 'bill_city' => ['Ort', 'City'], 'bill_country' => ['Land', 'Country']] as $k => $l) {
        if ($d[$k] === '' && !((strncmp($k, 'bill_', 5) === 0 || $k === 'nationality') && swpa_event_free($cfg))) {
            $e[$k] = $t("$l[0] fehlt.", "$l[1] is missing.");
        }
    }
    if (!is_email($d['email'])) {
        $e['email'] = $t('Bitte eine gültige E-Mail-Adresse angeben.', 'Please enter a valid e-mail address.');
    }
    if ($cfg['ddhf'] && !swpa_event_free($cfg) && !in_array($d['ddhf'], array_column($cfg['ddhf'], 'key'), true)) {
        $e['ddhf'] = $t('Bitte die DDHF-Ranglisten-Kategorie wählen.', 'Please choose your DDHF ranking category.');
    }
    if (swpa_event_hr_ask($cfg) && !preg_match('/^\d{1,8}$/', $d['hr_id'])) {
        $e['hr_id'] = $t('Bitte die HEMA-Ratings-ID angeben (nur Ziffern, 000 wenn du keine hast).',
                         'Please enter your HEMA Ratings ID (digits only, 000 if you have none).');
    }
    if (swpa_event_free($cfg)) {
        $d['payment'] = 'transfer';   // free event: nothing to pay, no payment question (total 0 = no invoice, no deadline)
    } elseif (!in_array($d['payment'], $cfg['payments'], true)) {
        $e['payment'] = $t('Bitte die Zahlungsart wählen.', 'Please choose a payment method.');
    } elseif ($d['payment'] === 'cash') {
        $cc = swpa_code_norm((string) ($in['cash_code'] ?? ''));
        if (!swpa_cash_allowed($cfg, (bool) $d['shirts'], $cc)) {
            $e['payment'] = swpa_cash_rule($cfg) === 'code' || $cc !== ''
                ? $t('Barzahlung geht nur nach Rücksprache mit uns – bitte den Barzahl-Code eingeben oder per Überweisung zahlen.',
                     'Cash payment is only possible after talking to us – please enter the cash code or pay by bank transfer.')
                : $t('Mit Shirt-Bestellung ist Barzahlung nur nach Rücksprache möglich – bitte uns kontaktieren (du bekommst einen Barzahl-Code) oder per Überweisung zahlen.',
                     'With a shirt order, cash payment is only possible after talking to us – please contact us (you will get a cash code) or pay by bank transfer.');
        } elseif ($cc !== '' && in_array($cc, (array) ($cfg['cash_codes'] ?? []), true)) {
            $d['cash_code'] = $cc;
        }
    }
    $main = false;
    $active = false;   // takes part in a tournament or workshop
    $tourDays = [];
    foreach (array_values(array_unique(array_map('strval', (array) ($in['items'] ?? [])))) as $k) {
        $it = swpa_item($cfg, $k);
        if (!$it) {
            continue;
        }
        $d['items'][] = $k;
        if (in_array($it['group'], ['tournament', 'workshop', 'other'], true)) {
            $main = true;
        }
        if (in_array($it['group'], ['tournament', 'workshop'], true)) {
            $active = true;
        }
        if ($it['group'] === 'tournament') {
            $tourDays[$it['day']] = true;
        }
    }
    if (!$main) {
        $e['items'] = $t('Bitte mindestens ein Turnier, einen Workshop oder ein Besucher*innenticket wählen.',
                         'Please choose at least one tournament, workshop or spectator ticket.');
    }
    foreach ($d['items'] as $k) {
        $it = swpa_item($cfg, $k);
        if ($it['group'] === 'rental' && $it['day'] !== '' && empty($tourDays[$it['day']])) {
            $e['items'] = $t('Eine Leihwaffe gibt es nur zusammen mit einem Turnier am selben Tag.',
                             'A loaner weapon is only available together with a tournament on the same day.');
        }
    }
    $ecAsk = !swpa_emergency_optional($cfg) || $d['ec_name'] !== '' || $d['ec_phone'] !== '';   // optional: only check when something was entered
    if ($active && swpa_event_emergency($cfg) && $ecAsk) {
        if ($d['ec_name'] === '') {
            $e['ec_name'] = $t('Notfallkontakt: Name fehlt.', 'Emergency contact: name is missing.');
        }
        if (strlen((string) preg_replace('/\D/', '', $d['ec_phone'])) < 5) {
            $e['ec_phone'] = $t('Notfallkontakt: Bitte eine gültige Telefonnummer angeben.', 'Emergency contact: please enter a valid phone number.');
        }
    }
    $ans = (array) ($in['answers'] ?? []);
    foreach ($cfg['questions'] ?? [] as $q) {
        $v = (string) ($ans[$q['key']] ?? '');
        if (in_array($v, array_column($q['options'], 'key'), true)) {
            $d['answers'][$q['key']] = $v;
        } elseif ($q['required']) {
            $e['q_' . $q['key']] = $t('Bitte beantworten: ', 'Please answer: ') . swpa_t($lang, $q['de'], $q['en']);
        }
    }
    // gift ticket: only if the event offers it (the server decides, not the form)
    if (!$backend && !empty($cfg['gift']) && !empty($in['gift'])) {
        $d['gift'] = swpa_gift_input($in);
    }
    $given = (array) ($in['consents'] ?? []);
    foreach ($cfg['consents'] as $c) {
        $v = (string) ($given[$c['key']] ?? '');
        if (isset($d['gift']) && swpa_consent_is_photo($c)) {
            $d['consents'][$c['key']] = 'no';   // the gifted person decides about photos at check-in
            continue;
        }
        if (!swpa_consent_relevant($cfg, $c, $d['items'])) {
            // not needed for this selection (e.g. results transfer without a matching tournament): not asked, stored as not given
            $d['consents'][$c['key']] = ($c['type'] ?? 'check') === 'yesno' ? '' : 'no';
            continue;
        }
        if (($c['type'] ?? 'check') === 'yesno') {
            $d['consents'][$c['key']] = $v === 'yes' ? 'yes' : ($v === 'no' ? 'no' : '');
            if ($c['required'] && $d['consents'][$c['key']] === '') {
                $e['c_' . $c['key']] = $t('Bitte Ja oder Nein wählen: ', 'Please choose yes or no: ') . mb_strimwidth(swpa_t($lang, $c['de'], $c['en']), 0, 60, '…');
            }
        } else {
            $d['consents'][$c['key']] = $v !== '' ? 'yes' : 'no';
            if ($c['required'] && $v === '') {
                $e['consents'] = $t('Bitte alle Pflicht-Zustimmungen bestätigen.', 'Please confirm all required consents.');
            }
        }
    }
    return [$d, $e];
}

/** Days with tournament or workshop participation (keys). */
function swpa_reg_days(array $cfg, array $items): array {
    $days = [];
    foreach ($items as $k) {
        $it = swpa_item($cfg, $k);
        if ($it && in_array($it['group'], ['tournament', 'workshop'], true) && $it['day'] !== '') {
            $days[$it['day']] = true;
        }
    }
    return array_values(array_filter(array_column($cfg['days'], 'key'), fn($k) => isset($days[$k])));
}

/** Ticket price for n participation days ('day_prices' = [1 day, 2 days, ...]). */
function swpa_ticket_price(array $cfg, int $n): float {
    $p = $cfg['day_prices'] ?? [];
    if ($n < 1 || !$p) {
        return 0.0;
    }
    return (float) $p[min($n, count($p)) - 1];
}

/** Workshop only: participation days but no tournament. */
function swpa_reg_workshop_only(array $cfg, array $items): bool {
    foreach ($items as $k) {
        $it = swpa_item($cfg, $k);
        if ($it && $it['group'] === 'tournament') {
            return false;
        }
    }
    return (bool) swpa_reg_days($cfg, $items);
}

/** Day ticket price of a selection (workshop only: reduced by the event's percentage). */
function swpa_reg_ticket(array $cfg, array $items): float {
    $p = swpa_ticket_price($cfg, count(swpa_reg_days($cfg, $items)));
    if (swpa_reg_workshop_only($cfg, $items)) {
        $fixed = swpa_workshop_price($cfg);
        return $fixed !== null ? $fixed : round($p * swpa_workshop_pct($cfg) / 100, 2);
    }
    // tournament on one day + workshop on a day without tournament: own price
    $combo = swpa_workshop_combo($cfg);
    return $combo !== null && swpa_reg_workshop_day_extra($cfg, $items) ? $combo : $p;
}

/** Is there a workshop on a day without a tournament (while a tournament is booked on another day)? */
function swpa_reg_workshop_day_extra(array $cfg, array $items): bool {
    $tour = [];
    $ws = [];
    foreach ($items as $k) {
        $it = swpa_item($cfg, $k);
        if ($it && $it['day'] !== '' && $it['group'] === 'tournament') {
            $tour[$it['day']] = true;
        } elseif ($it && $it['day'] !== '' && $it['group'] === 'workshop') {
            $ws[$it['day']] = true;
        }
    }
    return $tour && array_diff_key($ws, $tour);
}

/**
 * Price parts: ticket (day ticket + tournament/workshop items), extras (buffet, rental, other), discount, total.
 * A discount code takes its percentage of the ticket (and of the extras it covers: buffet, rental, other, shirts – chosen per code)
 * plus its fixed amount, at most that base. With a fixed price the ticket costs that price if a tournament is booked (otherwise nothing).
 */
function swpa_reg_price(array $cfg, array $items, ?array $disc = null, array $shirts = []): array {
    $ticket = swpa_reg_ticket($cfg, $items);
    $scope = swpa_code_extras($disc);
    $shirtSum = 0.0;
    foreach ($shirts as $sh) {
        $shirtSum += swpa_shirt_price($cfg, (array) $sh);
    }
    $extras = 0.0;
    $covered = in_array('shirts', $scope, true) ? $shirtSum : 0.0;   // extras (and shirts) the code also discounts
    foreach ($items as $k) {
        $it = swpa_item($cfg, $k);
        if (!$it) {
            continue;
        }
        if (in_array($it['group'], ['tournament', 'workshop'], true)) {
            $ticket += (float) $it['price'];
        } else {
            $extras += (float) $it['price'];
            $covered += in_array($it['group'], $scope, true) ? (float) $it['price'] : 0;
        }
    }
    $discount = 0.0;
    if ($disc && ($disc['fixed'] ?? '') !== '') {
        // fixed price: the ticket costs 'fixed' if a tournament is booked, otherwise nothing; extras only those the code covers (pct/amount)
        $tour = false;
        foreach ($items as $k) {
            $tour = $tour || (swpa_item($cfg, $k)['group'] ?? '') === 'tournament';
        }
        $discount = max(0, $ticket - ($tour ? (float) $disc['fixed'] : 0));
        if ($covered > 0) {
            $discount += min($covered, $covered * (float) $disc['pct'] / 100 + (float) $disc['amount']);
        }
        $discount = round($discount, 2);
    } elseif ($disc) {
        $base = $ticket + $covered;
        $discount = round(min($base, $base * (float) $disc['pct'] / 100 + (float) $disc['amount']), 2);
    }
    $rank = swpa_rank_fee($cfg, $items, $disc)[1];   // ranking fee is passed on: not discounted, only waived by codes that say so
    return ['ticket' => round($ticket, 2), 'extras' => round($extras, 2), 'discount' => $discount, 'shirts' => round($shirtSum, 2), 'ranking' => $rank,
            'total' => round($ticket + $extras - $discount + $shirtSum + $rank, 2)];
}

function swpa_reg_total(array $cfg, array $items, ?array $disc = null, array $shirts = []): float {
    return swpa_reg_price($cfg, $items, $disc, $shirts)['total'];
}

/** Active registrations of an event that used a discount code. */
function swpa_code_uses(int $event_id, string $code): int {
    $n = 0;
    foreach (swpa_reg_ids($event_id) as $id) {
        if (get_post_meta($id, '_swpa_status', true) === 'cancelled') {
            continue;
        }
        $data = get_post_meta($id, '_swpa_data', true);
        $n += ($data['discount']['code'] ?? '') === $code ? 1 : 0;
    }
    return $n;
}

/** Number of active registrations per item key for one event. */
function swpa_item_counts(int $event_id): array {
    $n = [];
    foreach (swpa_reg_ids($event_id) as $id) {
        if (get_post_meta($id, '_swpa_status', true) === 'cancelled') {
            continue;
        }
        $data = get_post_meta($id, '_swpa_data', true);
        foreach ((array) ($data['items'] ?? []) as $k) {
            $n[$k] = ($n[$k] ?? 0) + 1;
        }
    }
    return $n;
}

function swpa_reg_ids(int $event_id): array {
    return array_map('intval', get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1,
        'fields' => 'ids', 'meta_key' => '_swpa_event', 'meta_value' => $event_id, 'orderby' => 'ID', 'order' => 'ASC']));
}

function swpa_reg_get(int $id): ?array {
    $p = get_post($id);
    if (!$p || $p->post_type !== 'swpa_reg') {
        return null;
    }
    $data = get_post_meta($id, '_swpa_data', true);
    return [
        'id' => $id, 'created' => $p->post_date, 'event' => (int) get_post_meta($id, '_swpa_event', true),
        'data' => is_array($data) ? $data : [], 'lang' => get_post_meta($id, '_swpa_lang', true) ?: 'de',
        'total' => (float) get_post_meta($id, '_swpa_total', true),
        'status' => get_post_meta($id, '_swpa_status', true) ?: 'registered',
        'paid' => (bool) get_post_meta($id, '_swpa_paid', true),
        'checkin' => (bool) get_post_meta($id, '_swpa_checkin', true),
        'invoice' => get_post_meta($id, '_swpa_invoice', true) ?: null,
        'admin_note' => (string) get_post_meta($id, '_swpa_admin_note', true),
        'type' => get_post_meta($id, '_swpa_type', true) ?: 'participant',
        'override' => get_post_meta($id, '_swpa_override', true),
        'roles' => (array) (get_post_meta($id, '_swpa_roles', true) ?: []),   // set by hand, see roles.php
        'mails' => get_post_meta($id, '_swpa_mails', true) ?: [],
        'test' => (bool) get_post_meta($id, '_swpa_test', true),
        'lines' => get_post_meta($id, '_swpa_lines', true) ?: null,   // frozen lines, see swpa_reg_freeze_lines()
    ];
}

/** Simple lock via add_option (fails while it exists). */
function swpa_lock(string $name): void {
    for ($i = 0; $i < 50 && !add_option("swpa_lock_$name", (string) time(), '', false); $i++) {
        if (time() - (int) get_option("swpa_lock_$name") > 30) {
            delete_option("swpa_lock_$name");
        }
        usleep(100000);
    }
}

function swpa_unlock(string $name): void {
    delete_option("swpa_lock_$name");
}

/**
 * Validate and store a registration. Returns ['ok' => true, 'id', 'total', 'invoice'] or ['ok' => false, 'errors'].
 * Capacity is checked under a lock so two people cannot take the last place at the same time.
 */
function swpa_reg_create(array $cfg, array $in, string $lang): array {
    [$d, $e] = swpa_reg_validate($cfg, $in, $lang);
    if ($e) {
        return ['ok' => false, 'errors' => $e];
    }
    swpa_lock('reg');
    try {
        $counts = swpa_item_counts($cfg['id']);
        foreach ($d['items'] as $k) {
            $it = swpa_item($cfg, $k);
            if ($it['cap'] > 0 && ($counts[$k] ?? 0) >= $it['cap']) {
                return ['ok' => false, 'waitlist' => true, 'errors' => ['items' => swpa_t($lang,
                    "„{$it['de']}“ ist leider ausgebucht.", '"' . swpa_t('en', $it['de'], $it['en']) . '" is fully booked.')]];
            }
        }
        $ttype = $d['discount']['type'] ?? 'participant';
        $tcap = swpa_type_cap($cfg, $ttype);
        if ($tcap > 0 && (swpa_type_counts($cfg['id'])[$ttype] ?? 0) >= $tcap) {
            return ['ok' => false, 'waitlist' => true, 'errors' => ['type' => swpa_t($lang,
                'Für diese Ticketart sind leider alle Tickets vergeben.', 'All tickets of this type have been taken.')]];
        }
        $disc = $d['discount'];
        if ($disc && $disc['max'] > 0 && swpa_code_uses($cfg['id'], $disc['code']) >= $disc['max']) {
            return ['ok' => false, 'errors' => ['code' => swpa_t($lang, 'Der Rabattcode ist schon aufgebraucht.', 'The discount code has already been used up.')]];
        }
        if (isset($d['gift'])) {   // who gave the consents for the gifted person, and when
            $d['gift']['consent_by'] = ($d['bill_name'] ?: $d['gift']['from']) ?: $d['email'];
            $d['gift']['consent_at'] = current_time('mysql');
        }
        $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish',
                              'post_title' => "{$d['last']}, {$d['first']}"], true);
        if (is_wp_error($id)) {
            return ['ok' => false, 'errors' => ['form' => 'Speichern fehlgeschlagen / saving failed']];
        }
        $total = swpa_reg_total($cfg, $d['items'], $disc, $d['shirts']);
        update_post_meta($id, '_swpa_event', $cfg['id']);
        update_post_meta($id, '_swpa_data', $d);
        if ($disc && ($disc['type'] ?? 'participant') !== 'participant') {
            update_post_meta($id, '_swpa_type', $disc['type']);
        }
        update_post_meta($id, '_swpa_lang', $lang);
        update_post_meta($id, '_swpa_total', $total);
        update_post_meta($id, '_swpa_status', 'registered');
        if (!empty($cfg['test']) && current_user_can(SWPA_CAP)) {
            update_post_meta($id, '_swpa_test', 1);   // test run: own invoice numbers, marked in mails and PDF
        }
    } finally {
        swpa_unlock('reg');
    }
    swpa_reg_freeze_lines($id);
    $inv = $total > 0 ? swpa_invoice_create($id) : null;   // nothing to pay: no invoice, no number used up
    swpa_mail_confirmation($id);
    swpa_mail_admin($id);
    return ['ok' => true, 'id' => $id, 'total' => $total, 'invoice' => $inv['number'] ?? ''];
}

/**
 * Invoice/summary lines [label, price|null (= included)] in the registration's language: the ones frozen when the ticket was
 * booked or last changed, so later price or text changes in the event do not alter issued invoices.
 */
function swpa_reg_lines(array $cfg, array $reg, ?string $lang = null): array {
    $lang = $lang ?? $reg['lang'];
    return $reg['lines'][$lang] ?? swpa_reg_calc_lines($cfg, $reg, $lang);
}

/** Store the lines of a registration (DE + EN) as calculated from the event right now. */
function swpa_reg_freeze_lines(int $id): void {
    $reg = swpa_reg_get($id);
    $cfg = $reg ? swpa_event_cfg($reg['event']) : null;
    if ($cfg) {
        update_post_meta($id, '_swpa_lines', ['de' => swpa_reg_calc_lines($cfg, $reg, 'de'), 'en' => swpa_reg_calc_lines($cfg, $reg, 'en')]);
    }
}

/** Once after the update to 0.3.8: freeze the lines of older registrations (admin_init runs before any event can be saved). */
function swpa_lines_migrate(): void {
    if (get_option('swpa_lines_frozen')) {
        return;
    }
    foreach (get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $id) {
        if (!get_post_meta($id, '_swpa_lines', true)) {
            swpa_reg_freeze_lines((int) $id);
        }
    }
    update_option('swpa_lines_frozen', 1, true);
}
add_action('admin_init', 'swpa_lines_migrate', 1);

/** Calculate the lines from the current event configuration. */
function swpa_reg_calc_lines(array $cfg, array $reg, string $lang): array {
    $items = $reg['data']['items'] ?? [];
    $out = [];
    $days = swpa_reg_days($cfg, $items);
    if ($days && !empty($cfg['day_prices'])) {
        $names = implode(', ', array_map(fn($k) => swpa_t($lang, swpa_day($cfg, $k)['de'], swpa_day($cfg, $k)['en']), $days));
        $n = count($days);
        if (swpa_reg_workshop_only($cfg, $items)) {
            $pct = rtrim(rtrim(number_format(swpa_workshop_pct($cfg), 1, $lang === 'en' ? '.' : ',', ''), '0'), '.,');
            $label = swpa_workshop_price($cfg) !== null ? swpa_t($lang, "Workshopticket $names (nur Workshop, ohne Turnier)", "Workshop ticket $names (workshop only, no tournament)")
                   : ($n === 1 ? swpa_t($lang, "Workshopticket $names (nur Workshop, $pct % des Tagestickets)", "Workshop ticket $names (workshop only, $pct % of the day ticket)")
                              : swpa_t($lang, "Workshopticket $n Tage: $names (nur Workshop, $pct % des Tickets)", "Workshop ticket $n days: $names (workshop only, $pct % of the ticket)"));
        } else {
            $label = swpa_reg_ticket($cfg, $items) !== swpa_ticket_price($cfg, $n) && swpa_workshop_combo($cfg) !== null
                ? swpa_t($lang, "$n Tage: $names (Turnier + Workshop an einem anderen Tag)", "$n days: $names (tournament + workshop on another day)")
                : ($n === 1 ? swpa_t($lang, "Tagesticket $names (Turnier und/oder Workshop)", "Day ticket $names (tournament and/or workshop)")
                              : swpa_t($lang, "$n Tage: $names (Turnier und/oder Workshop)", "$n days: $names (tournament and/or workshop)"));
        }
        $out[] = ['label' => $label, 'price' => swpa_reg_ticket($cfg, $items)];
    }
    foreach ($items as $k) {
        $it = swpa_item($cfg, $k);
        if (!$it) {
            continue;
        }
        $day = swpa_day($cfg, $it['day']);
        $label = swpa_t($lang, $it['de'], $it['en']);
        if ($day && !str_contains(mb_strtolower($label), mb_strtolower(swpa_t($lang, $day['de'], $day['en'])))) {
            $label .= ' (' . swpa_t($lang, $day['de'], $day['en']) . ')';
        }
        // tournaments/workshops covered by the day ticket show "inklusive", everything else its price (also 0,00 €)
        $inTicket = $it['price'] <= 0 && in_array($it['group'], ['tournament', 'workshop'], true) && !empty($cfg['day_prices']);
        $out[] = ['label' => $label, 'price' => $inTicket ? null : (float) $it['price']];
    }
    [$rn, $ramount] = swpa_rank_fee($cfg, $items, $reg['data']['discount'] ?? null);
    if ($rn > 0) {
        $rl = swpa_t($lang, $cfg['rank_de'] ?? 'Ranglistenpauschale (DDHF)', ($cfg['rank_en'] ?? '') ?: 'Ranking fee (DDHF)');
        $out[] = ['label' => $rl . ($rn > 1 ? " × $rn" : ''), 'price' => $ramount];
    }
    foreach ((array) ($reg['data']['shirts'] ?? []) as $sh) {
        $out[] = ['label' => swpa_shirt_label($cfg, (array) $sh, $lang), 'price' => swpa_shirt_price($cfg, (array) $sh)];
    }
    $disc = $reg['data']['discount'] ?? null;
    if ($disc) {
        $off = swpa_reg_price($cfg, $items, $disc, (array) ($reg['data']['shirts'] ?? []))['discount'];
        if ($off >= 0.01) {
            $out[] = ['label' => swpa_t($lang, 'Rabatt', 'Discount') . ' (' . ($disc['label'] !== '' ? $disc['label'] . ', ' : '') . $disc['code'] . ')', 'price' => -$off];
        }
    }
    // free ticket types / manual price: one line that brings the lines to the stored total
    $sum = array_sum(array_map(fn($l) => (float) $l['price'], $out));
    $diff = round((float) $reg['total'] - $sum, 2);
    if (abs($diff) >= 0.01) {
        $type = $reg['type'] ?? 'participant';
        $out[] = ['label' => $type !== 'participant' && ($reg['override'] ?? '') === ''
                      ? swpa_t($lang, 'Freiticket (' . (SWPA_TYPES[$type] ?? $type) . ')', 'Free ticket (' . (SWPA_TYPES_EN[$type] ?? $type) . ')')
                      : swpa_t($lang, 'Preisanpassung', 'Price adjustment'),
                  'price' => $diff];
    }
    return $out;
}

/**
 * Total for a registration: participants (and anyone who used a discount code) pay the calculated price minus the discount,
 * other ticket types are free; a manual price (override) wins.
 */
function swpa_reg_compute_total(array $cfg, array $data, string $type, $override): float {
    if ($override !== '' && $override !== null) {
        return round(max(0, (float) $override), 2);
    }
    $disc = $data['discount'] ?? null;
    $shirts = (array) ($data['shirts'] ?? []);
    // free ticket types still pay for their shirts
    return $type === 'participant' || $disc ? swpa_reg_total($cfg, $data['items'] ?? [], $disc, $shirts) : array_sum(array_intersect_key(swpa_reg_price($cfg, $data['items'] ?? [], null, $shirts), ['shirts' => 1, 'ranking' => 1]));
}

/** Everything the price of a registration depends on (same basis = the booked price and lines stay as they are). */
function swpa_reg_price_basis(array $data, string $type, $override): array {
    $items = array_values((array) ($data['items'] ?? []));
    sort($items);
    return [$items, (array) ($data['shirts'] ?? []), $data['discount'] ?? null, $type, (string) $override];
}

/**
 * Create (id 0) or update a registration from the backend form ($in already unslashed). Only name, e-mail and the formats are enforced;
 * public rules (required consents, at least one item, rental only with tournament) are not.
 * Returns ['ok' => bool, 'id' => int, 'errors' => [], 'changed_total' => bool].
 */
function swpa_reg_save_admin(array $cfg, int $id, array $in): array {
    $lang = swpa_lang($in['lang'] ?? 'de');
    [$d, $e] = swpa_reg_validate($cfg, $in, 'de', true);
    $e = array_intersect_key($e, array_flip(['first', 'last', 'email', 'code', 'shirts']));   // backend: shirts also after the order deadline
    $oldReg = $id ? swpa_reg_get($id) : null;
    $oldGift = $oldReg ? swpa_gift($oldReg) : null;
    if (isset($in['gift_form'])) {   // the form had the gift fields
        if (!empty($in['gift']) && (!empty($cfg['gift']) || $oldGift)) {
            $d['gift'] = swpa_gift_input($in, true);
            $d['gift']['consent_by'] = (string) ($oldGift['consent_by'] ?? '');
            $d['gift']['consent_at'] = (string) ($oldGift['consent_at'] ?? '');
            if ($d['gift']['email'] === '' && trim((string) ($in['gift_email'] ?? '')) !== '') {
                $e['gift_email'] = 'Die E-Mail der beschenkten Person ist ungültig.';
            }
        }
    } elseif ($oldGift) {
        $d['gift'] = $oldGift;
    }
    $oldDisc = $oldReg['data']['discount'] ?? null;
    // keep the stored discount when the code is unchanged (also if it was removed from the event meanwhile)
    if ($oldDisc && swpa_code_norm((string) ($in['code'] ?? $oldDisc['code'])) === $oldDisc['code']) {
        $d['discount'] = $oldDisc;
        unset($e['code']);
    }
    if (isset($e['code'])) {
        $e['code'] = 'Rabattcode unbekannt (Codes stehen im Event).';
    }
    if ($d['hr_id'] !== '' && !preg_match('/^\d{1,8}$/', $d['hr_id'])) {
        $e['hr_id'] = 'Die HEMA-Ratings-ID besteht nur aus Ziffern.';
    }
    if (!in_array($d['payment'], array_keys(SWPA_PAYMENTS), true)) {
        $d['payment'] = $cfg['payments'][0] ?? 'transfer';
    }
    if ($e) {
        return ['ok' => false, 'id' => $id, 'errors' => $e, 'changed_total' => false];
    }
    $type = isset(SWPA_TYPES[$in['type'] ?? '']) ? $in['type'] : 'participant';
    $ov = trim(str_replace(',', '.', (string) ($in['override'] ?? '')));
    $ov = $ov === '' || !is_numeric($ov) ? '' : (string) round(max(0, (float) $ov), 2);
    $old = $id ? swpa_reg_get($id) : null;
    if ($id && (!$old || $old['event'] !== $cfg['id'])) {
        return ['ok' => false, 'id' => $id, 'errors' => ['form' => 'Anmeldung nicht gefunden.'], 'changed_total' => false];
    }
    if (!$id) {
        $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => "{$d['last']}, {$d['first']}"], true);
        if (is_wp_error($id)) {
            return ['ok' => false, 'id' => 0, 'errors' => ['form' => 'Speichern fehlgeschlagen.'], 'changed_total' => false];
        }
        update_post_meta($id, '_swpa_event', $cfg['id']);
    } else {
        wp_update_post(['ID' => $id, 'post_title' => "{$d['last']}, {$d['first']}"]);
    }
    // only a changed booking is priced again; saving a note or "paid" keeps the price at which it was booked
    $keep = $old && $old['lines'] && swpa_reg_price_basis($old['data'], $old['type'], $old['override']) == swpa_reg_price_basis($d, $type, $ov);
    $total = $keep ? $old['total'] : swpa_reg_compute_total($cfg, $d, $type, $ov);
    update_post_meta($id, '_swpa_data', $d);
    update_post_meta($id, '_swpa_lang', $lang);
    update_post_meta($id, '_swpa_type', $type);
    update_post_meta($id, '_swpa_override', $ov);
    update_post_meta($id, '_swpa_total', $total);
    update_post_meta($id, '_swpa_status', isset(SWPA_STATUS[$in['status'] ?? '']) ? $in['status'] : 'registered');
    if (!$keep) {
        swpa_reg_freeze_lines($id);
    }
    $was_paid = (bool) get_post_meta($id, '_swpa_paid', true);
    update_post_meta($id, '_swpa_paid', !empty($in['paid']) ? 1 : 0);
    update_post_meta($id, '_swpa_checkin', !empty($in['checkin']) ? 1 : 0);
    update_post_meta($id, '_swpa_admin_note', mb_substr(sanitize_textarea_field((string) ($in['admin_note'] ?? '')), 0, 2000));
    if (isset($in['roles_form'])) {   // only when the form had the role checkboxes
        swpa_reg_set_roles($id, array_map('strval', array_filter((array) ($in['roles'] ?? []), 'is_scalar')));
    }
    swpa_after_paid_change($id, $was_paid);
    if ($old && empty($in['no_mail'])) {
        $new = swpa_reg_get($id);
        if ($old['status'] !== 'cancelled' && $new['status'] === 'cancelled') {
            swpa_mail_auto($id, 'cancelled');
        } elseif ($new['status'] !== 'cancelled' && swpa_reg_signature($old) !== swpa_reg_signature($new)) {
            swpa_mail_auto($id, 'changed');
        }
    }
    $changed = $old && $old['invoice'] && abs($old['total'] - $total) >= 0.01;
    return ['ok' => true, 'id' => $id, 'errors' => [], 'changed_total' => (bool) $changed, 'old_total' => $old ? $old['total'] : null];
}

/** Cancel a registration; the automatic cancellation mail goes out once. */
function swpa_reg_cancel(int $id): void {
    $was = get_post_meta($id, '_swpa_status', true);
    update_post_meta($id, '_swpa_status', 'cancelled');
    if ($was !== 'cancelled') {
        swpa_mail_auto($id, 'cancelled');
    }
}

function swpa_reg_set_flag(int $id, string $flag, bool $on): bool {
    if (!in_array($flag, ['paid', 'checkin'], true) || !swpa_reg_get($id)) {
        return false;
    }
    $was = (bool) get_post_meta($id, '_swpa_paid', true);
    update_post_meta($id, "_swpa_$flag", $on ? 1 : 0);
    if ($flag === 'paid') {
        swpa_after_paid_change($id, $was);
    }
    return true;
}

function swpa_reg_log_mail(int $id, string $subject): void {
    $log = get_post_meta($id, '_swpa_mails', true);
    $log = is_array($log) ? $log : [];
    $log[] = ['date' => current_time('mysql'), 'subject' => $subject, 'user' => get_current_user_id()];
    update_post_meta($id, '_swpa_mails', array_slice($log, -50));
}

/** Traffic-light level of a fill ratio: green below 70 %, yellow below 90 %, red from 90 %. */
function swpa_capacity_level(int $n, int $cap): string {
    $pct = $cap > 0 ? $n / $cap * 100 : 0;
    return $pct >= 90 ? 'red' : ($pct >= 70 ? 'yellow' : 'green');
}

/** Statistics over the active (not cancelled) registrations of an event. */
function swpa_event_stats(array $cfg): array {
    $st = ['regs' => 0, 'cancelled' => 0, 'items' => [], 'days' => [], 'types' => [], 'sum' => 0.0, 'paid' => 0.0, 'open' => 0.0,
           'n_paid' => 0, 'n_open' => 0, 'roles' => [], 'payments' => [], 'answers' => [], 'consents' => []];
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        $r = swpa_reg_get($id);
        if ($r['status'] === 'cancelled') {
            $st['cancelled']++;
            continue;
        }
        $st['regs']++;
        $st['types'][$r['type']] = ($st['types'][$r['type']] ?? 0) + 1;
        foreach (swpa_reg_roles($cfg, $r) as $k) {
            $st['roles'][$k] = ($st['roles'][$k] ?? 0) + 1;
        }
        $items = $r['data']['items'] ?? [];
        foreach ($items as $k) {
            $st['items'][$k] = ($st['items'][$k] ?? 0) + 1;
        }
        foreach (swpa_reg_days($cfg, $items) as $dk) {
            $st['days'][$dk] = ($st['days'][$dk] ?? 0) + 1;
        }
        $st['sum'] += $r['total'];
        if ($r['total'] > 0) {
            $p = $r['data']['payment'] ?? '';
            $st['payments'][$p] = ($st['payments'][$p] ?? 0) + 1;
            if ($r['paid']) {
                $st['paid'] += $r['total'];
                $st['n_paid']++;
            } else {
                $st['open'] += $r['total'];
                $st['n_open']++;
            }
        }
        foreach ((array) ($r['data']['answers'] ?? []) as $q => $o) {
            $st['answers'][$q][$o] = ($st['answers'][$q][$o] ?? 0) + 1;
        }
        foreach ((array) ($r['data']['consents'] ?? []) as $c => $v) {
            $st['consents'][$c][$v === 'yes' ? 'yes' : ($v === 'no' ? 'no' : 'none')] = ($st['consents'][$c][$v === 'yes' ? 'yes' : ($v === 'no' ? 'no' : 'none')] ?? 0) + 1;
        }
    }
    return $st;
}

/** Replace {vorname} {nachname} {betrag} {rechnung} {event} in a mail text. */
/** Pick the language part of a bilingual text "Deutsch #### English" (no separator = same text for all). */
function swpa_lang_part(string $text, string $lang): string {
    $parts = preg_split('/\s*####\s*/', $text, 2);
    return trim(count($parts) === 2 ? $parts[$lang === 'en' ? 1 : 0] : $text);
}

function swpa_mail_placeholders(string $text, array $cfg, array $reg, bool $to_gifted = false): string {
    $l = $reg['lang'];
    $set = swpa_settings();
    $t = fn($de, $en) => swpa_t($l, $de, $en);
    $lines = '';
    foreach (swpa_reg_lines($cfg, $reg) as $ln) {
        $lines .= '- ' . $ln['label'] . ': ' . ($ln['price'] === null ? $t('inklusive', 'included') : swpa_money($ln['price'], $l)) . "\n";
    }
    $lines .= $t('Summe', 'Total') . ': ' . swpa_money($reg['total'], $l);
    $ref = trim(($reg['invoice']['number'] ?? '') . ' ' . ($reg['data']['last'] ?? ''));
    $bank = trim("{$set['holder']}\nIBAN: {$set['iban']}\nBIC: {$set['bic']}\n{$set['bank']}");
    $first = (string) ($reg['data']['first'] ?? '');
    $last = (string) ($reg['data']['last'] ?? '');
    $text = swpa_lang_part($text, $l);
    if (!$to_gifted && swpa_gift($reg)) {   // gift: the mail goes to the giver, so the salutation names the giver
        $first = swpa_gift_giver($reg);
        $last = '';
        $text = str_replace($first === '' ? [' {nachname}', ' {vorname}'] : [' {nachname}'], '', $text);
    }
    return strtr($text, [
        '{vorname}' => $first, '{nachname}' => $last,
        '{betrag}' => swpa_money($reg['total'], $l), '{rechnung}' => $reg['invoice']['number'] ?? '',
        '{event}' => swpa_t($l, $cfg['title_de'], $cfg['title_en']),
        '{positionen}' => $lines, '{bankdaten}' => $bank, '{verwendungszweck}' => $ref,
        '{frist}' => (string) ($cfg['pay_days'] ?? 14), '{signatur}' => $set['signature'],
    ]);
}

/** Payment confirmation (template 'paid', see Mail-Vorlagen), with the invoice marked as paid attached. */
function swpa_mail_paid(int $id): bool {
    return swpa_mail_send_tpl($id, 'paid');
}

/** Called whenever "paid" may have changed: sends the confirmation once when it switches to paid. */
function swpa_after_paid_change(int $id, bool $was_paid): void {
    $reg = swpa_reg_get($id);
    if ($reg && !$was_paid && $reg['paid']) {
        if ($reg['total'] > 0) {
            swpa_mail_auto($id, 'paid');
        }
        /** Fires once when a registration switches to paid (by hand, bulk action or bank matching). */
        do_action('swpa_order_paid', $id);
    }
}

function swpa_option_label(array $opts, string $key, string $lang): string {
    foreach ($opts as $o) {
        if ($o['key'] === $key) {
            return swpa_t($lang, $o['de'], $o['en']);
        }
    }
    return '';
}

function swpa_reg_summary_text(array $cfg, array $reg): string {
    $l = $reg['lang'];
    $d = $reg['data'];
    $t = fn($de, $en) => swpa_t($l, $de, $en);
    $ddhf = swpa_option_label($cfg['ddhf'], (string) ($d['ddhf'] ?? ''), $l);
    $gift = swpa_gift($reg);
    $s = ($gift ? $t('Beschenkte Person', 'Gift for') : $t('Name', 'Name')) . ": {$d['first']} {$d['last']}\n"
        . ($gift && $gift['from'] !== '' ? $t('Geschenk von', 'Gift from') . ": {$gift['from']}\n" : '')
        . ($gift && $gift['msg'] !== '' ? $t('Gruß', 'Message') . ': ' . str_replace("\n", ' ', $gift['msg']) . "\n" : '')
        . (trim((string) ($d['nationality'] ?? '')) !== '' ? $t('Nationalität', 'Nationality') . ': ' . $d['nationality'] . "\n" : '')
        . $t('Verein', 'Club') . ": {$d['club']}\n"
        . ($ddhf ? swpa_t($l, $cfg['ddhf_label_de'] ?? 'DDHF', $cfg['ddhf_label_en'] ?? 'DDHF') . ": $ddhf\n" : '')
        . (trim((string) ($d['hr_id'] ?? '')) !== '' ? "HEMA Ratings ID: {$d['hr_id']}\n" : '');
    foreach ($cfg['questions'] ?? [] as $q) {
        if (isset($d['answers'][$q['key']])) {
            $s .= swpa_t($l, $q['de'], $q['en']) . ': ' . swpa_option_label($q['options'], $d['answers'][$q['key']], $l) . "\n";
        }
    }
    $s .= "\n";
    foreach (swpa_reg_lines($cfg, $reg) as $ln) {
        $s .= '- ' . $ln['label'] . ': ' . ($ln['price'] === null ? $t('inklusive', 'included') : swpa_money($ln['price'], $l)) . "\n";
    }
    $s .= $t('Summe', 'Total') . ': ' . swpa_money($reg['total'], $l) . "\n"
        . (swpa_event_free($cfg) ? "\n" : $t('Zahlungsart', 'Payment') . ': ' . swpa_t($l, ...SWPA_PAYMENTS[$d['payment']]) . "\n\n")
        . (trim((string) $d['bill_name']) !== ''
            ? $t('Rechnungsadresse', 'Billing address') . ":\n{$d['bill_name']}\n{$d['bill_street']}\n{$d['bill_zip']} {$d['bill_city']}\n{$d['bill_country']}\n\n" : '')
        . $t('Zustimmungen', 'Consents') . ($gift ? $t(' (von der schenkenden Person)', ' (given by the person making the gift)') : '') . ":\n";
    foreach ($cfg['consents'] as $c) {
        if (!swpa_consent_relevant($cfg, $c, (array) ($d['items'] ?? []))) {
            continue;   // not asked for this selection
        }
        $yes = ($d['consents'][$c['key']] ?? 'no') === 'yes';
        $s .= ($yes ? '[x] ' : '[ ] ') . mb_strimwidth(swpa_t($l, $c['de'], $c['en']), 0, 90, '…') . "\n";
    }
    if ($d['note'] !== '') {
        $s .= "\n" . $t('Anmerkung', 'Note') . ": {$d['note']}\n";
    }
    return $s;
}

function swpa_mail_confirmation(int $id): void {
    $reg = swpa_reg_get($id);
    $cfg = $reg ? swpa_event_cfg($reg['event']) : null;
    if (!$reg || !$cfg) {
        return;
    }
    [$subject, $body, $qrPos] = swpa_confirmation_content($cfg, $reg);
    $files = [];
    if ($reg['invoice']) {
        $files[] = swpa_invoice_pdf_file($id);   // the invoice (every payment method); confirmation + invoice is the download on the page
    }
    if (swpa_gift($reg)) {
        $files[] = swpa_gift_pdf_file($id);      // second file: ticket confirmation without price, to pass on
    }
    // bank transfer: HTML part with the GiroCode as embedded image (the text part stays as it is)
    $gc = $qrPos >= 0 ? swpa_girocode_for_reg($reg) : null;
    $hook = $gc ? swpa_girocode_mail_hook($body, $qrPos, $gc, $reg['lang']) : null;
    wp_mail($reg['data']['email'], $subject, $body, swpa_mail_headers(), array_filter($files));
    if ($hook) {
        remove_action('phpmailer_init', $hook);
    }
    foreach (array_filter($files) as $f) {
        @unlink($f);
        @rmdir(dirname($f));
    }
}

/** Subject and text of the confirmation mail (also used for the admin preview). */
function swpa_confirmation_content(array $cfg, array $reg): array {
    $l = $reg['lang'];
    $t = fn($de, $en) => swpa_t($l, $de, $en);
    $set = swpa_settings();
    $title = swpa_t($l, $cfg['title_de'], $cfg['title_en']);
    $inv = $reg['invoice'];
    $gift = swpa_gift($reg);
    $body = ($gift ? swpa_gift_mail_intro($cfg, $reg)
        : $t("Hallo {$reg['data']['first']},\n\nvielen Dank für deine Anmeldung zu $title! Hier deine Angaben:\n\n",
             "Hi {$reg['data']['first']},\n\nthank you for registering for $title! Your details:\n\n"))
        . swpa_reg_summary_text($cfg, $reg) . "\n";
    if ($inv && !$gift) {
        $body .= $t("Im Anhang findest du die Rechnung als PDF.\n\n", "Attached you will find the invoice as a PDF.\n\n");
    }
    $qrPos = -1;   // where the HTML part shows the GiroCode (see payment/girocode.php)
    if ($reg['data']['payment'] === 'transfer' && $inv && $reg['total'] > 0) {
        $body .= $t("Bitte überweise den Betrag innerhalb von {$cfg['pay_days']} Tagen auf folgendes Konto (Rechnung siehe Anhang):\n",
                    "Please transfer the amount within {$cfg['pay_days']} days to the following account (invoice attached, see above):\n")
            . $t('Kontoinhaber', 'Account holder') . ": {$set['holder']}\nIBAN: {$set['iban']}\nBIC: {$set['bic']}\n"
            . $t('Verwendungszweck', 'Reference') . ": {$inv['number']} {$reg['data']['last']}\n"
            . $t('Betrag', 'Amount') . ': ' . swpa_money($reg['total'], $l) . "\n\n";
        if (swpa_girocode_for_reg($reg)) {
            $body .= $t("Tipp: Mit dem GiroCode (QR-Code) in dieser E-Mail oder auf der Rechnung kannst du mit deiner Banking-App überweisen – alle Daten sind schon ausgefüllt.\n\n",
                        "Tip: with the GiroCode (QR code) in this e-mail or on the invoice you can pay with your banking app – all details are filled in.\n\n");
            $qrPos = strlen($body);
        }
    } elseif ($reg['total'] <= 0) {
        $body .= swpa_event_free($cfg) ? '' : $t("Es ist nichts zu bezahlen.\n\n", "Nothing is due.\n\n");
    } elseif ($reg['data']['payment'] === 'cash') {
        $body .= $t("Du bezahlst bar vor Ort beim Check-in.\n\n", "You pay in cash on site at check-in.\n\n");
    }
    $body .= $t("Wenn sich etwas ändert oder du absagen musst, antworte einfach auf diese E-Mail.\n\nViele Grüße\n",
                "If anything changes or you need to cancel, just reply to this e-mail.\n\nBest regards\n")
        . ($set['signature'] !== '' ? $set['signature'] . "\n" : '') . $set['name'] . "\n";
    if (!empty($reg['test'])) {
        $qrPos = -1;
        $body = $t("*** TESTLAUF – diese Anmeldung ist ein Test und nicht gültig. Bitte nichts bezahlen. ***\n\n",
                   "*** TEST RUN – this registration is a test and not valid. Please do not pay. ***\n\n") . $body;
    }
    $subject = $gift ? $t("Dein Geschenkticket für $title", "Your gift ticket for $title") : $t("Anmeldung $title", "Registration $title");
    return [(!empty($reg['test']) ? '[TEST] ' : '') . $subject . ($inv ? " ({$inv['number']})" : ''), $body, $qrPos];
}

function swpa_mail_admin(int $id): void {
    $reg = swpa_reg_get($id);
    $cfg = $reg ? swpa_event_cfg($reg['event']) : null;
    $to = swpa_settings()['notify'];
    if (!$reg || !$cfg || !is_email($to)) {
        return;
    }
    $reg['lang'] = 'de';
    $gift = swpa_gift($reg) ? ' (Geschenk)' : '';
    $body = (!empty($reg['test']) ? "TESTLAUF (Testmodus)\n\n" : '') . "Neue Anmeldung{$gift} zu {$cfg['title_de']}:\n\n" . swpa_reg_summary_text($cfg, $reg)
        . "\nE-Mail" . ($gift ? ' (schenkende Person)' : '') . ": {$reg['data']['email']}\n\nBackend: " . admin_url('admin.php?page=swpa&event=' . $cfg['id']) . "\n";
    wp_mail($to, (!empty($reg['test']) ? '[TEST] ' : '') . "Neue Anmeldung {$cfg['title_de']}: {$reg['data']['first']} {$reg['data']['last']}{$gift}", $body,
            ['Content-Type: text/plain; charset=UTF-8', 'Reply-To: ' . $reg['data']['email']]);
}

/** Fields kept when the personal data of a registration with an invoice is deleted (needed to reproduce the invoice). */
const SWPA_PURGE_KEEP = ['first', 'last', 'club', 'bill_name', 'bill_street', 'bill_zip', 'bill_city', 'bill_country', 'payment', 'items', 'shirts'];

/**
 * Delete the personal data of one registration after the retention period.
 * With an invoice (also replaced ones): keep only what the invoice shows (SWPA_PURGE_KEEP, amounts, number, paid) -> 'anon'.
 * Without an invoice: delete the registration completely -> 'deleted'. Already purged: 'skip'.
 */
function swpa_reg_purge(int $id): string {
    $reg = swpa_reg_get($id);
    if (!$reg) {
        return 'skip';
    }
    if (get_post_meta($id, '_swpa_purged', true)) {
        return 'skip';
    }
    if (!$reg['invoice'] && !get_post_meta($id, '_swpa_invoice_history', true)) {
        wp_delete_post($id, true);
        return 'deleted';
    }
    update_post_meta($id, '_swpa_data', array_intersect_key($reg['data'], array_flip(SWPA_PURGE_KEEP)));
    foreach (['_swpa_admin_note', '_swpa_mails', '_swpa_checkin', '_swpa_roles'] as $k) {
        delete_post_meta($id, $k);
    }
    update_post_meta($id, '_swpa_purged', wp_date('Y-m-d'));
    return 'anon';
}

/** Purge all registrations of an event. Returns ['anon' => n, 'deleted' => n]. */
function swpa_event_purge(int $event_id): array {
    $n = ['anon' => 0, 'deleted' => 0, 'skip' => 0];
    foreach (swpa_reg_ids($event_id) as $rid) {
        $n[swpa_reg_purge($rid)]++;
    }
    swpa_wait_purge($event_id);
    $cfg = swpa_event_cfg($event_id);
    if ($cfg) {
        $cfg['purged'] = wp_date('Y-m-d');
        swpa_event_store($event_id, $cfg);
    }
    return $n;
}

/** Events whose retention period is over but whose registration data was not deleted yet. */
function swpa_events_purge_due(): array {
    $due = [];
    foreach (swpa_event_list() as $e) {
        $ts = swpa_event_purge_due_ts($e);
        if ($ts && time() >= $ts && empty($e['purged']) && swpa_reg_ids($e['id'])) {
            $due[] = $e;
        }
    }
    return $due;
}
