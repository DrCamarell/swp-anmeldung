<?php
/* Backend: menu "Anmeldungen" – statistics, ticket list, edit/new ticket, e-mails, invoice PDF, CSV export, settings. */

defined('ABSPATH') || exit;

add_action('admin_menu', function () {
    add_menu_page('Anmeldungen', 'Anmeldungen', SWPA_CAP, 'swpa', 'swpa_admin_list_page', 'dashicons-tickets-alt', 26);
    add_submenu_page('swpa', 'Anmeldungen', 'Übersicht', SWPA_CAP, 'swpa', 'swpa_admin_list_page');
    add_submenu_page('swpa', 'Ticket', 'Neues Ticket', SWPA_CAP, 'swpa-edit', 'swpa_admin_edit_page');
    add_submenu_page('swpa', 'Shirts', 'Shirts', SWPA_CAP, 'swpa-shirts', 'swpa_admin_shirts_page');
    add_submenu_page('swpa', 'Warteliste', 'Warteliste', SWPA_CAP, 'swpa-wait', 'swpa_admin_wait_page');
    add_submenu_page('swpa', 'E-Mails', 'E-Mails', SWPA_CAP, 'swpa-mail', 'swpa_admin_mail_page');
    add_submenu_page('swpa', 'Mail-Vorlagen', 'Mail-Vorlagen', SWPA_CAP, 'swpa-mailtpl', 'swpa_admin_mailtpl_page');
    add_submenu_page('swpa', 'Events', 'Events', SWPA_CAP, 'swpa-events', function () {
        if (function_exists('swpa_admin_events_page')) {
            swpa_admin_events_page();
        } else {
            echo '<div class="wrap"><h1>Events</h1><p>Event-Verwaltung fehlt (admin_event.php).</p></div>';
        }
    });
    add_submenu_page('swpa', 'Einstellungen', 'Einstellungen', SWPA_CAP, 'swpa-settings', 'swpa_admin_settings_page');
});

add_action('admin_enqueue_scripts', function ($hook) {
    if (!str_contains((string) $hook, 'swpa')) {
        return;
    }
    wp_enqueue_style('swpa-admin', SWPA_URL . 'assets/admin.css', [], SWPA_VERSION);
    wp_enqueue_script('swpa-admin', SWPA_URL . 'assets/admin.js', [], SWPA_VERSION, true);
    wp_localize_script('swpa-admin', 'SWPA', ['ajax' => admin_url('admin-ajax.php')]);
});

/* ---------- helpers ---------- */

function swpa_admin_check(): void {
    if (!current_user_can(SWPA_CAP)) {
        wp_die('Keine Berechtigung.', 403);
    }
}

/** Event from ?event= (or the newest one). */
function swpa_admin_event(): ?array {
    $id = (int) ($_REQUEST['event'] ?? 0);
    if ($id) {
        return swpa_event_cfg($id);
    }
    $list = swpa_event_list();
    return $list[0] ?? null;
}

function swpa_admin_url(string $page, array $args = []): string {
    return add_query_arg($args, admin_url('admin.php?page=' . $page));
}

function swpa_admin_notice(): void {
    $m = sanitize_text_field(wp_unslash((string) ($_GET['swpa_msg'] ?? '')));
    if ($m !== '') {
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($m) . '</p></div>';
    }
    $e = sanitize_text_field(wp_unslash((string) ($_GET['swpa_err'] ?? '')));
    if ($e !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html($e) . '</p></div>';
    }
}

function swpa_admin_event_select(?array $cfg, string $page): void {
    $list = swpa_event_list();
    echo '<form method="get" class="swpa-eventsel"><input type="hidden" name="page" value="' . esc_attr($page) . '">'
        . '<label>Event: <select name="event" onchange="this.form.submit()">';
    foreach ($list as $ev) {
        echo '<option value="' . (int) $ev['id'] . '"' . selected($cfg['id'] ?? 0, $ev['id'], false) . '>' . esc_html($ev['title_de']) . '</option>';
    }
    echo '</select></label></form>';
}

/** Short label of an item, with the day if it does not already contain it. */
function swpa_admin_item_label(array $cfg, array $it): string {
    $day = swpa_day($cfg, $it['day']);
    $l = $it['de'];
    if ($day && !str_contains(mb_strtolower($l), mb_strtolower($day['de']))) {
        $l .= ' (' . $day['de'] . ')';
    }
    return $l;
}

/** Registrations of an event filtered by the list filters. */
function swpa_admin_filtered(array $cfg, array $f): array {
    $out = [];
    $q = mb_strtolower(trim((string) ($f['s'] ?? '')));
    $payF = in_array($f['paid'] ?? '', ['partial', 'overdue'], true) ? $f['paid'] : '';
    $sums = $payF !== '' ? swpa_pay_alloc_sums() : [];
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        $r = swpa_reg_get($id);
        if ($payF !== '') {
            $ps = swpa_pay_state($r, $sums[$id] ?? 0);
            if ($payF === 'partial' ? $ps['key'] !== 'partial' : empty($ps['overdue'])) {
                continue;
            }
        }
        $status = $f['status'] ?? 'registered';
        if ($status !== 'all' && $r['status'] !== $status) {
            continue;
        }
        if (($f['paid'] ?? '') === 'yes' && !$r['paid']) {
            continue;
        }
        if (($f['paid'] ?? '') === 'no' && ($r['paid'] || $r['total'] <= 0)) {
            continue;
        }
        if (($f['type'] ?? '') !== '' && $r['type'] !== $f['type']) {
            continue;
        }
        if (($f['role'] ?? '') !== '' && !in_array($f['role'], swpa_reg_roles($cfg, $r), true)) {
            continue;
        }
        if (($f['item'] ?? '') !== '' && !in_array($f['item'], $r['data']['items'] ?? [], true)) {
            continue;
        }
        if ((($f['gift'] ?? '') === 'yes' && !swpa_gift($r)) || (($f['gift'] ?? '') === 'no' && swpa_gift($r))) {
            continue;
        }
        $cash = ($r['data']['payment'] ?? '') === 'cash';
        if ((($f['pay'] ?? '') === 'cash' && !$cash) || (($f['pay'] ?? '') === 'transfer' && $cash)) {
            continue;
        }
        if ((($f['checkin'] ?? '') === 'yes' && !$r['checkin']) || (($f['checkin'] ?? '') === 'no' && $r['checkin'])) {
            continue;
        }
        if (($f['club'] ?? '') !== '' && mb_strtolower(trim((string) ($r['data']['club'] ?? ''))) !== mb_strtolower($f['club'])) {
            continue;
        }
        if ($q !== '') {
            $hay = mb_strtolower(implode(' ', [$r['data']['first'] ?? '', $r['data']['last'] ?? '', $r['data']['club'] ?? '',
                                               $r['data']['email'] ?? '', $r['invoice']['number'] ?? '']));
            if (!str_contains($hay, $q)) {
                continue;
            }
        }
        $out[] = $r;
    }
    return $out;
}

function swpa_admin_filters_from_request(): array {
    $g = fn($k) => sanitize_text_field(wp_unslash((string) ($_REQUEST[$k] ?? '')));
    return ['status' => $g('status') ?: 'registered', 'paid' => $g('paid'), 'type' => $g('type'), 'role' => $g('role'), 'item' => $g('item'), 's' => $g('s'),
            'pay' => $g('pay'), 'checkin' => $g('checkin'), 'club' => trim($g('club')), 'gift' => $g('gift')];
}

/** Show gift fields and columns for this event: switch on, or there already are gift tickets. */
function swpa_admin_has_gifts(array $cfg): bool {
    if (!empty($cfg['gift'])) {
        return true;
    }
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        if (swpa_gift(swpa_reg_get($id))) {
            return true;
        }
    }
    return false;
}

/** Reminder for the check-in: the gifted person has not confirmed consents and photo choice themselves yet. */
function swpa_admin_gift_todo(array $r): string {
    $g = swpa_gift($r);
    return $g && empty($g['checked']) && $r['status'] !== 'cancelled' ? 'Geschenk: Zustimmungen und Foto kurz bestätigen lassen' : '';
}

function swpa_admin_gift_pdf_url(int $id): string {
    return wp_nonce_url(admin_url('admin-post.php?action=swpa_gift_pdf&id=' . $id), 'swpa_gift_pdf_' . $id);
}

add_action('admin_post_swpa_gift_pdf', function () {
    swpa_admin_check();
    $id = (int) ($_GET['id'] ?? 0);
    check_admin_referer('swpa_gift_pdf_' . $id);
    $pdf = swpa_gift_pdf($id);
    if ($pdf === null) {
        wp_die('Kein Geschenkticket.');
    }
    nocache_headers();
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . swpa_gift_filename(swpa_reg_get($id)) . '"');
    echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- binary PDF
    exit;
});

/** Sortable columns of the ticket list (key => [label, sort type]); sorting happens client-side in admin.js. */
const SWPA_LIST_COLS = [
    'inv' => ['Rechnung', 'str'], 'name' => ['Name', 'str'], 'club' => ['Verein', 'str'], 'type' => ['Typ', 'str'], 'roles' => ['Rollen', 'str'],
    'pos' => ['Positionen', 'str'], 'amount' => ['Betrag', 'num'], 'pay' => ['Zahlung', 'str'], 'paid' => ['Bezahlt', 'num'],
    'status' => ['Status', 'str'], 'checkin' => ['Check-in', 'num'], 'date' => ['Angemeldet', 'num'],
];

/** Sort column + direction from the request (kept in the URL so filtering and bulk actions keep it). */
function swpa_admin_sort_from_request(): array {
    $by = sanitize_key((string) ($_GET['orderby'] ?? ''));
    $order = sanitize_key((string) ($_GET['order'] ?? ''));
    if (!isset(SWPA_LIST_COLS[$by])) {
        return ['', ''];
    }
    return [$by, $order === 'desc' ? 'desc' : 'asc'];
}

/** Distinct clubs of an event (case-insensitive), sorted. */
function swpa_admin_clubs(array $cfg): array {
    $clubs = [];
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        $c = trim((string) (swpa_reg_get($id)['data']['club'] ?? ''));
        if ($c !== '' && !isset($clubs[mb_strtolower($c)])) {
            $clubs[mb_strtolower($c)] = $c;
        }
    }
    uasort($clubs, fn($a, $b) => strcasecmp($a, $b));
    return array_values($clubs);
}

/* ---------- list page with statistics ---------- */

function swpa_admin_list_page(): void {
    swpa_admin_check();
    $cfg = swpa_admin_event();
    echo '<div class="wrap swpa-admin"><h1 class="wp-heading-inline">Anmeldungen</h1>';
    if (!$cfg) {
        echo '<p>Noch kein Event angelegt. <a href="' . esc_url(swpa_admin_url('swpa-events')) . '">Event anlegen</a></p></div>';
        return;
    }
    echo ' <a class="page-title-action" href="' . esc_url(swpa_admin_url('swpa-edit', ['event' => $cfg['id'], 'new' => 1])) . '">Neues Ticket</a>';
    echo ' <a class="page-title-action" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=swpa_csv&event=' . $cfg['id']), 'swpa_csv')) . '">CSV-Export</a>';
    swpa_admin_notice();
    swpa_admin_event_select($cfg, 'swpa');
    swpa_admin_stats($cfg);

    $f = swpa_admin_filters_from_request();
    $regs = swpa_admin_filtered($cfg, $f);
    $paySums = swpa_pay_alloc_sums(array_column($regs, 'id'));   // bank payments (Zahlungsabgleich)
    [$orderby, $order] = swpa_admin_sort_from_request();
    // filters (orderby/order hidden fields are kept up to date by admin.js)
    echo '<form method="get" class="swpa-filters"><input type="hidden" name="page" value="swpa"><input type="hidden" name="event" value="' . (int) $cfg['id'] . '">'
        . '<input type="hidden" name="orderby" value="' . esc_attr($orderby) . '"><input type="hidden" name="order" value="' . esc_attr($order) . '">';
    echo '<select name="status">';
    foreach (['registered' => 'aktiv', 'cancelled' => 'storniert', 'all' => 'alle'] as $k => $l) {
        echo '<option value="' . $k . '"' . selected($f['status'], $k, false) . ">$l</option>";
    }
    echo '</select><select name="paid"><option value="">bezahlt: alle</option><option value="yes"' . selected($f['paid'], 'yes', false)
        . '>bezahlt</option><option value="no"' . selected($f['paid'], 'no', false) . '>offen</option><option value="partial"'
        . selected($f['paid'], 'partial', false) . '>teilweise bezahlt</option><option value="overdue"' . selected($f['paid'], 'overdue', false) . '>überfällig</option></select>';
    echo '<select name="type"><option value="">alle Typen</option>';
    foreach (SWPA_TYPES as $k => $l) {
        echo '<option value="' . $k . '"' . selected($f['type'], $k, false) . '>' . esc_html($l) . '</option>';
    }
    echo '</select><select name="role"><option value="">alle Rollen</option>';
    foreach (SWPA_ROLES as $k => $l) {
        echo '<option value="' . $k . '"' . selected($f['role'], $k, false) . '>' . esc_html($l) . '</option>';
    }
    echo '</select><select name="item"><option value="">alle Positionen</option>';
    foreach ($cfg['items'] as $it) {
        echo '<option value="' . esc_attr($it['key']) . '"' . selected($f['item'], $it['key'], false) . '>' . esc_html(swpa_admin_item_label($cfg, $it)) . '</option>';
    }
    echo '</select><select name="pay"><option value="">Zahlung: alle</option><option value="transfer"' . selected($f['pay'], 'transfer', false)
        . '>Überweisung</option><option value="cash"' . selected($f['pay'], 'cash', false) . '>bar</option></select>';
    echo '<select name="checkin"><option value="">Check-in: alle</option><option value="yes"' . selected($f['checkin'], 'yes', false)
        . '>eingecheckt</option><option value="no"' . selected($f['checkin'], 'no', false) . '>nicht eingecheckt</option></select>';
    if (swpa_admin_has_gifts($cfg)) {
        echo '<select name="gift"><option value="">Geschenk: alle</option><option value="yes"' . selected($f['gift'], 'yes', false)
            . '>nur Geschenke</option><option value="no"' . selected($f['gift'], 'no', false) . '>ohne Geschenke</option></select>';
    }
    echo '<select name="club"><option value="">alle Vereine</option>';
    $clubs = swpa_admin_clubs($cfg);
    if ($f['club'] !== '' && !in_array(mb_strtolower($f['club']), array_map('mb_strtolower', $clubs), true)) {
        $clubs[] = $f['club'];
    }
    foreach ($clubs as $c) {
        echo '<option value="' . esc_attr($c) . '"' . selected(mb_strtolower($f['club']), mb_strtolower($c), false) . '>' . esc_html($c) . '</option>';
    }
    $reset = swpa_admin_url('swpa', array_filter(['event' => $cfg['id'], 'orderby' => $orderby, 'order' => $order]));
    echo '</select><input type="search" name="s" value="' . esc_attr($f['s']) . '" placeholder="Name, Verein, E-Mail, Rechnung">'
        . '<button class="button">Filtern</button> <a class="swpa-reset" href="' . esc_url($reset) . '">Filter zurücksetzen</a>'
        . ' <span class="swpa-count">' . count($regs) . ' Tickets</span></form>';

    // table + bulk
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('swpa_bulk');
    echo '<input type="hidden" name="action" value="swpa_bulk"><input type="hidden" name="event" value="' . (int) $cfg['id'] . '">';
    echo '<div class="swpa-bulk"><select name="bulk"><option value="">Aktion für markierte …</option><option value="paid">als bezahlt markieren</option>'
        . '<option value="unpaid">als nicht bezahlt markieren</option><option value="cancel">stornieren</option><option value="restore">wieder aktivieren</option>'
        . '<option value="mail">E-Mail schreiben</option><option value="delete">endgültig löschen</option>';
    foreach (['roleadd_' => 'Rolle hinzufügen', 'roledel_' => 'Rolle entfernen'] as $prefix => $group) {
        echo '<optgroup label="' . $group . '">';
        foreach (swpa_roles_manual() as $k => $l) {
            echo '<option value="' . $prefix . $k . '">' . ($prefix === 'roleadd_' ? '+ ' : '− ') . esc_html($l) . '</option>';
        }
        echo '</optgroup>';
    }
    echo '</select> <button class="button swpa-bulk-go">Ausführen</button>'
        . ' <span class="swpa-selcount">0 markiert</span></div>';
    echo '<table class="widefat striped swpa-table" data-orderby="' . esc_attr($orderby) . '" data-order="' . esc_attr($order) . '"><thead><tr><td class="check-column"><input type="checkbox" class="swpa-all"></td>';
    foreach (SWPA_LIST_COLS as $k => [$label, $type]) {
        echo '<th class="swpa-sort' . ($k === 'amount' ? ' num' : '') . '" data-col="' . esc_attr($k) . '" data-type="' . esc_attr($type) . '" tabindex="0" title="Sortieren">'
            . esc_html($label) . '<span class="swpa-ind"></span></th>';
    }
    echo '<th>Aktionen</th></tr></thead><tbody>';
    foreach ($regs as $r) {
        $d = $r['data'];
        $pos = [];
        foreach ($d['items'] ?? [] as $k) {
            $it = swpa_item($cfg, $k);
            if ($it) {
                $pos[] = swpa_admin_item_label($cfg, $it);
            }
        }
        $edit = swpa_admin_url('swpa-edit', ['id' => $r['id'], 'event' => $cfg['id']]);
        $name = ($d['last'] ?? '') . ', ' . ($d['first'] ?? '');
        $type = SWPA_TYPES[$r['type']] ?? $r['type'];
        $roles = swpa_reg_roles($cfg, $r);
        $pay = ($d['payment'] ?? '') === 'cash' ? 'bar' : 'Überweisung';
        $status = SWPA_STATUS[$r['status']] ?? $r['status'];
        $ts = strtotime($r['created']);
        $ds = fn($v) => ' data-sort="' . esc_attr((string) $v) . '"';
        echo '<tr data-id="' . (int) $r['id'] . '"' . ($r['status'] === 'cancelled' ? ' class="swpa-cancelled"' : '') . '>'
            . '<th class="check-column"><input type="checkbox" name="ids[]" value="' . (int) $r['id'] . '"></th>'
            . '<td' . $ds($r['invoice']['number'] ?? '') . '>' . esc_html($r['invoice']['number'] ?? '–') . '</td>'
            . '<td' . $ds($name) . '><a href="' . esc_url($edit) . '"><strong>' . esc_html($name) . '</strong></a>' . (!empty($r['test']) ? ' <span class="swpa-test-tag">TEST</span>' : '') . (swpa_gift($r) ? ' <span class="swpa-gift-tag">Geschenk</span>' : '') . '<br><small>' . esc_html($d['email'] ?? '') . (swpa_gift($r) ? ' (schenkende Person)' : '') . '</small></td>'
            . '<td' . $ds($d['club'] ?? '') . '>' . esc_html($d['club'] ?? '') . '</td>'
            . '<td' . $ds($type) . '>' . esc_html($type) . '</td>'
            . '<td class="swpa-roles"' . $ds(swpa_role_labels($roles)) . '>' . swpa_role_badges($cfg, $r, $roles) . '</td>'
            . '<td class="swpa-pos"' . $ds(implode(', ', $pos)) . '>' . esc_html(implode(', ', $pos)) . '</td>'
            . '<td class="num"' . $ds(round($r['total'], 2)) . '>' . esc_html(swpa_money($r['total'])) . '</td>'
            . '<td' . $ds($pay) . '>' . esc_html($pay) . '</td>'
            . '<td' . $ds($r['total'] <= 0 ? -1 : (int) $r['paid']) . '>' . swpa_admin_toggle($r, 'paid') . swpa_pay_list_note($r, $paySums[$r['id']] ?? 0) . '</td>'
            . '<td' . $ds($status) . '>' . esc_html($status) . '</td>'
            . '<td' . $ds((int) $r['checkin']) . '>' . swpa_admin_toggle($r, 'checkin')
            . (swpa_admin_gift_todo($r) !== '' ? '<br><small class="swpa-gift-todo">' . esc_html(swpa_admin_gift_todo($r)) . '</small>' : '') . '</td>'
            . '<td' . $ds($ts ?: 0) . ' class="swpa-date">' . esc_html($ts ? date('d.m.Y H:i', $ts) : '') . '</td>'
            . '<td><a href="' . esc_url($edit) . '">Bearbeiten</a>'
            . ' | <a class="swpa-maillink" href="' . esc_url(swpa_admin_url('swpa-mail', ['event' => $cfg['id'], 'ids' => $r['id']])) . '">E-Mail</a>'
            . ($r['invoice'] ? ' | <a href="' . esc_url(swpa_admin_pdf_url($r['id'])) . '">PDF</a>' : '') . '</td></tr>';
    }
    if (!$regs) {
        echo '<tr><td colspan="14">Keine Anmeldungen.</td></tr>';
    }
    echo '</tbody></table></form></div>';
}

function swpa_admin_pdf_url(int $id): string {
    return wp_nonce_url(admin_url('admin-post.php?action=swpa_pdf&id=' . $id), 'swpa_pdf_' . $id);
}

function swpa_admin_toggle(array $r, string $flag): string {
    $on = $flag === 'paid' ? $r['paid'] : $r['checkin'];
    if ($flag === 'paid' && $r['total'] <= 0) {
        return '<span class="swpa-muted">–</span>';
    }
    $url = wp_nonce_url(admin_url("admin-post.php?action=swpa_toggle&id={$r['id']}&flag=$flag&on=" . ($on ? 0 : 1)), 'swpa_toggle_' . $r['id']);
    return '<a href="' . esc_url($url) . '" class="swpa-toggle' . ($on ? ' is-on' : '') . '" data-id="' . (int) $r['id'] . '" data-flag="' . $flag
        . '" data-nonce="' . esc_attr(wp_create_nonce('swpa_toggle_' . $r['id'])) . '">' . ($on ? '✔ ja' : '✘ nein') . '</a>';
}

/** Card with a progress bar per limited item and ticket type (unlimited ones are left out). */
function swpa_admin_capacity_card(array $cfg, array $st): void {
    $rows = [];
    foreach (SWPA_TYPES as $k => $l) {
        $cap = swpa_type_cap($cfg, $k);
        if ($cap > 0) {
            $rows[] = ['Ticketart: ' . $l, (int) ($st['types'][$k] ?? 0), $cap];
        }
    }
    foreach (SWPA_GROUPS as $g => $gl) {
        foreach ($cfg['items'] as $it) {
            if ($it['group'] === $g && (int) $it['cap'] > 0) {
                $rows[] = [$gl[0] . ': ' . swpa_admin_item_label($cfg, $it), (int) ($st['items'][$it['key']] ?? 0), (int) $it['cap']];
            }
        }
    }
    if (!$rows) {
        return;
    }
    echo '<div class="swpa-card swpa-card-capacity"><h3>Belegung</h3><table class="widefat"><tbody>';
    foreach ($rows as [$label, $n, $cap]) {
        $pct = (int) round($n / $cap * 100);
        $lvl = swpa_capacity_level($n, $cap);
        echo '<tr><th>' . esc_html($label) . '</th><td class="swpa-bar-cell"><div class="swpa-bar swpa-bar-' . $lvl . '" role="progressbar" aria-valuemin="0" aria-valuemax="' . $cap
            . '" aria-valuenow="' . $n . '"><span style="width:' . min(100, $pct) . '%"></span></div></td><td class="swpa-bar-num">' . $n . ' / ' . $cap
            . ' <small>(' . $pct . ' %)</small>' . ($n > $cap ? ' <strong class="swpa-over">überbucht</strong>' : '') . '</td></tr>';
    }
    echo '</tbody></table><p class="description">Grün unter 70 %, gelb ab 70 %, rot ab 90 %. Positionen ohne Platzgrenze sind nicht aufgeführt.</p></div>';
}

function swpa_admin_stats(array $cfg): void {
    $st = swpa_event_stats($cfg);
    $cell = function (array $it) use ($st) {
        $n = $st['items'][$it['key']] ?? 0;
        return $n . ($it['cap'] > 0 ? ' / ' . $it['cap'] : '');
    };
    echo '<div class="swpa-stats">';
    swpa_admin_capacity_card($cfg, $st);
    // per day
    $days = $cfg['days'];
    $days[] = ['key' => '', 'de' => 'ohne Tag'];
    echo '<div class="swpa-card"><h3>Je Tag</h3><table class="widefat"><thead><tr><th></th>';
    foreach ($days as $d) {
        echo '<th>' . esc_html($d['de']) . '</th>';
    }
    echo '</tr></thead><tbody><tr><th>Teilnahme (Turnier/Workshop)</th>';
    foreach ($days as $d) {
        echo '<td><strong>' . ($d['key'] === '' ? '' : (int) ($st['days'][$d['key']] ?? 0)) . '</strong></td>';
    }
    echo '</tr>';
    foreach (SWPA_GROUPS as $g => $gl) {
        $rows = array_filter($cfg['items'], fn($it) => $it['group'] === $g);
        foreach ($rows as $it) {
            echo '<tr><th>' . esc_html($gl[0] . ': ' . $it['de']) . '</th>';
            foreach ($days as $d) {
                echo '<td>' . ($it['day'] === $d['key'] ? esc_html($cell($it)) : '') . '</td>';
            }
            echo '</tr>';
        }
    }
    echo '</tbody></table></div>';

    // money and types
    echo '<div class="swpa-card"><h3>Tickets & Geld</h3><table class="widefat"><tbody>'
        . '<tr><th>Aktive Tickets</th><td>' . (int) $st['regs'] . ' <small>(' . (int) $st['cancelled'] . ' storniert)</small></td></tr>';
    foreach (SWPA_TYPES as $k => $l) {
        if (!empty($st['types'][$k])) {
            echo '<tr><th>' . esc_html($l) . '</th><td>' . (int) $st['types'][$k] . '</td></tr>';
        }
    }
    echo '<tr><th>Summe</th><td>' . esc_html(swpa_money($st['sum'])) . '</td></tr>'
        . '<tr><th>Bezahlt</th><td>' . esc_html(swpa_money($st['paid'])) . ' (' . (int) $st['n_paid'] . ')</td></tr>'
        . '<tr><th>Offen</th><td>' . esc_html(swpa_money($st['open'])) . ' (' . (int) $st['n_open'] . ')</td></tr>';
    foreach ($st['payments'] as $p => $n) {
        echo '<tr><th>' . esc_html(SWPA_PAYMENTS[$p][0] ?? $p) . '</th><td>' . (int) $n . '</td></tr>';
    }
    echo '</tbody></table></div>';

    // roles (a person can have several), each linked to the filtered list
    echo '<div class="swpa-card swpa-card-roles"><h3>Rollen</h3><table class="widefat"><tbody>';
    foreach (SWPA_ROLES as $k => $l) {
        echo '<tr><th><a href="' . esc_url(swpa_admin_url('swpa', ['event' => $cfg['id'], 'role' => $k])) . '">' . esc_html($l) . '</a></th><td>' . (int) ($st['roles'][$k] ?? 0) . '</td></tr>';
    }
    echo '</tbody></table></div>';

    // answers and consents
    echo '<div class="swpa-card"><h3>Fragen & Zustimmungen</h3><table class="widefat"><tbody>';
    foreach ($cfg['questions'] ?? [] as $q) {
        $parts = [];
        foreach ($q['options'] as $o) {
            $parts[] = esc_html($o['de']) . ': <strong>' . (int) ($st['answers'][$q['key']][$o['key']] ?? 0) . '</strong>';
        }
        echo '<tr><th>' . esc_html($q['de']) . '</th><td>' . implode(' · ', $parts) . '</td></tr>';
    }
    foreach ($cfg['consents'] as $c) {
        $y = (int) ($st['consents'][$c['key']]['yes'] ?? 0);
        $n = (int) ($st['consents'][$c['key']]['no'] ?? 0) + (int) ($st['consents'][$c['key']]['none'] ?? 0);
        echo '<tr><th title="' . esc_attr($c['de']) . '">' . esc_html(mb_strimwidth($c['de'], 0, 50, '…')) . '</th><td>ja <strong>' . $y . '</strong> · nein ' . $n . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
}

/* ---------- actions: toggle, bulk ---------- */

add_action('admin_post_swpa_toggle', 'swpa_action_toggle');
add_action('wp_ajax_swpa_toggle', 'swpa_action_toggle');

function swpa_action_toggle(): void {
    swpa_admin_check();
    $id = (int) ($_REQUEST['id'] ?? 0);
    check_admin_referer('swpa_toggle_' . $id);
    $flag = sanitize_key((string) ($_REQUEST['flag'] ?? ''));
    $on = !empty($_REQUEST['on']);
    $ok = swpa_reg_set_flag($id, $flag, $on);
    if (wp_doing_ajax()) {
        $ok ? wp_send_json_success(['on' => $on]) : wp_send_json_error();
    }
    wp_safe_redirect(wp_get_referer() ?: swpa_admin_url('swpa'));
    exit;
}

add_action('admin_post_swpa_bulk', function () {
    swpa_admin_check();
    check_admin_referer('swpa_bulk');
    $ids = array_map('intval', (array) ($_POST['ids'] ?? []));
    $bulk = sanitize_key((string) ($_POST['bulk'] ?? ''));
    $event = (int) ($_POST['event'] ?? 0);
    // back to the same filtered/sorted list (the referer carries filters and orderby/order; admin.js keeps it current)
    $back = remove_query_arg(['swpa_msg', 'swpa_err'], wp_get_referer() ?: swpa_admin_url('swpa', ['event' => $event]));
    if (!$ids || $bulk === '') {
        wp_safe_redirect(add_query_arg('swpa_err', 'Nichts markiert oder keine Aktion gewählt.', $back));
        exit;
    }
    if ($bulk === 'mail') {
        wp_safe_redirect(swpa_admin_url('swpa-mail', ['event' => $event, 'ids' => implode(',', $ids)]));
        exit;
    }
    $role = preg_match('/^role(add|del)_(\w+)$/', $bulk, $m) && isset(swpa_roles_manual()[$m[2]]) ? $m[2] : '';
    $n = 0;
    $auto = 0;
    foreach ($ids as $id) {
        $r = swpa_reg_get($id);
        if (!$r || $r['event'] !== $event) {
            continue;
        }
        if ($bulk === 'delete') {
            $n += swpa_reg_delete($id) ? 1 : 0;
            continue;
        }
        if ($role !== '') {
            $new = $m[1] === 'add' ? array_merge($r['roles'], [$role]) : array_diff($r['roles'], [$role]);
            swpa_reg_set_roles($id, $new);
            $auto += $m[1] === 'del' && in_array($role, swpa_reg_roles_auto(swpa_event_cfg($event), $r), true) ? 1 : 0;
            $n += in_array($role, $r['roles'], true) === ($m[1] === 'add') ? 0 : 1;
            continue;
        }
        match ($bulk) {
            'paid'    => swpa_reg_set_flag($id, 'paid', true),
            'unpaid'  => swpa_reg_set_flag($id, 'paid', false),
            'cancel'  => swpa_reg_cancel($id),
            'restore' => update_post_meta($id, '_swpa_status', 'registered'),
            default   => null,
        };
        $n++;
    }
    $msg = $bulk === 'delete' ? "$n Anmeldungen endgültig gelöscht." : "$n Tickets geändert.";
    if ($auto) {
        $msg .= " Bei $auto bleibt die Rolle, weil sie aus der Anmeldung kommt (Typ, Position oder Antwort).";
    }
    wp_safe_redirect(add_query_arg('swpa_msg', rawurlencode($msg), $back));
    exit;
});

/** Delete a registration completely (test entries, duplicates). Its invoice number is not given out again. */
function swpa_reg_delete(int $id): bool {
    $r = swpa_reg_get($id);
    return $r && wp_delete_post($id, true);
}

add_action('admin_post_swpa_delete', function () {
    swpa_admin_check();
    $id = (int) ($_POST['id'] ?? 0);
    check_admin_referer('swpa_delete_' . $id);
    $r = swpa_reg_get($id);
    $event = $r ? $r['event'] : 0;
    $ok = $r && swpa_reg_delete($id);
    wp_safe_redirect(add_query_arg($ok ? 'swpa_msg' : 'swpa_err', $ok ? 'Anmeldung endgültig gelöscht.' : 'Anmeldung nicht gefunden.',
        swpa_admin_url('swpa', ['event' => $event])));
    exit;
});

/* ---------- edit / new ticket ---------- */

function swpa_admin_edit_page(): void {
    swpa_admin_check();
    $id = (int) ($_GET['id'] ?? 0);
    $reg = $id ? swpa_reg_get($id) : null;
    $cfg = $reg ? swpa_event_cfg($reg['event']) : swpa_admin_event();
    echo '<div class="wrap swpa-admin">';
    if (!$cfg) {
        echo '<h1>Ticket</h1><p>Noch kein Event angelegt.</p></div>';
        return;
    }
    if ($id && !$reg) {
        echo '<h1>Ticket</h1><p>Anmeldung nicht gefunden.</p></div>';
        return;
    }
    $d = $reg['data'] ?? ['items' => [], 'answers' => [], 'consents' => [], 'payment' => $cfg['payments'][0] ?? 'transfer', 'bill_country' => 'Deutschland'];
    $v = fn($k) => esc_attr((string) ($d[$k] ?? ''));
    echo '<h1>' . ($reg ? 'Ticket bearbeiten: ' . esc_html(($d['first'] ?? '') . ' ' . ($d['last'] ?? '')) : 'Neues Ticket') . ' <small>– ' . esc_html($cfg['title_de']) . '</small></h1>';
    swpa_admin_notice();
    $purged = $reg ? get_post_meta($reg['id'], '_swpa_purged', true) : '';
    if ($purged) {
        echo '<div class="notice notice-info"><p>Personendaten am ' . esc_html(wp_date('d.m.Y', strtotime($purged)))
            . ' gelöscht (Speicherfrist). Erhalten sind nur die Angaben der Rechnung.</p></div>';
    }
    if ($reg) {
        echo '<p class="swpa-meta">Angemeldet am ' . esc_html(wp_date('d.m.Y H:i', strtotime($reg['created']))) . ' · Sprache ' . esc_html(strtoupper($reg['lang']))
            . ($reg['invoice'] ? ' · Rechnung ' . esc_html($reg['invoice']['number']) . ' vom ' . esc_html(wp_date('d.m.Y', strtotime($reg['invoice']['date'])))
                . ' · <a href="' . esc_url(swpa_admin_pdf_url($reg['id'])) . '">Rechnung PDF</a>' : ' · keine Rechnung')
            . ' · Betrag <strong>' . esc_html(swpa_money($reg['total'])) . '</strong></p>';
        $hist = get_post_meta($reg['id'], '_swpa_invoice_history', true);
        if (is_array($hist) && $hist) {
            echo '<p class="swpa-meta">Frühere Rechnungen: ' . esc_html(implode(', ', array_map(fn($h) => "{$h['number']} (" . swpa_money((float) ($h['total'] ?? 0)) . ", ersetzt {$h['replaced']})", $hist))) . '</p>';
        }
    }
    $gift = $reg ? swpa_gift($reg) : null;
    if ($reg && swpa_admin_gift_todo($reg) !== '') {
        echo '<div class="notice notice-warning inline"><p>' . esc_html(swpa_admin_gift_todo($reg)) . '.</p></div>';
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-edit">';
    wp_nonce_field('swpa_save');
    echo '<input type="hidden" name="action" value="swpa_save"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="event" value="' . (int) $cfg['id'] . '">';

    $in = fn($name, $label, $type = 'text') => '<label><span>' . esc_html($label) . '</span><input type="' . $type . '" name="' . $name . '" value="' . $v($name) . '"></label>';
    echo '<div class="swpa-cols"><fieldset><legend>Ticket</legend>';
    echo '<label><span>Typ</span><select name="type">';
    foreach (SWPA_TYPES as $k => $l) {
        echo '<option value="' . $k . '"' . selected($reg['type'] ?? 'participant', $k, false) . '>' . esc_html($l) . '</option>';
    }
    echo '</select></label>';
    $autoRoles = $reg ? swpa_reg_roles_auto($cfg, $reg) : [];
    echo '<div class="swpa-role-edit"><strong>Rollen (mehrere möglich)</strong><input type="hidden" name="roles_form" value="1">';
    foreach (swpa_roles_manual() as $k => $l) {
        echo '<label class="swpa-inline"><input type="checkbox" name="roles[]" value="' . $k . '"' . checked(in_array($k, $reg['roles'] ?? [], true), true, false) . '> ' . esc_html($l) . '</label>';
    }
    echo '<p class="description">' . ($autoRoles ? 'Automatisch aus der Anmeldung: <strong>' . esc_html(swpa_role_labels($autoRoles)) . '</strong>. ' : '')
        . 'Rollen ändern weder Preis noch Typ.</p></div>';
    echo '<label><span>Rabattcode (leer = keiner)</span><input type="text" name="code" value="' . esc_attr((string) ($d['discount']['code'] ?? '')) . '" style="text-transform:uppercase"></label>';
    echo '<label><span>Preis manuell (€, leer = automatisch)</span><input type="text" name="override" value="' . esc_attr((string) ($reg['override'] ?? '')) . '" placeholder="automatisch"></label>';
    echo '<label><span>Status</span><select name="status">';
    foreach (SWPA_STATUS as $k => $l) {
        echo '<option value="' . $k . '"' . selected($reg['status'] ?? 'registered', $k, false) . '>' . esc_html($l) . '</option>';
    }
    echo '</select></label>';
    echo '<label><span>Zahlung</span><select name="payment">';
    foreach (SWPA_PAYMENTS as $k => $l) {
        echo '<option value="' . $k . '"' . selected($d['payment'] ?? '', $k, false) . '>' . esc_html($l[0]) . '</option>';
    }
    echo '</select></label>';
    echo '<label><span>Sprache (Mails, Rechnung)</span><select name="lang"><option value="de">Deutsch</option><option value="en"' . selected($reg['lang'] ?? 'de', 'en', false) . '>Englisch</option></select></label>';
    echo '<label class="swpa-inline"><input type="checkbox" name="paid" value="1"' . checked(!empty($reg['paid']), true, false) . '> bezahlt</label>';
    if (!empty($reg['id'])) {
        swpa_pay_reg_box($reg);   // bank payments of this registration (Zahlungsabgleich)
    }
    echo '<label class="swpa-inline"><input type="checkbox" name="checkin" value="1"' . checked(!empty($reg['checkin']), true, false) . '> eingecheckt</label>';
    echo '<label><span>Interne Notiz</span><textarea name="admin_note" rows="3">' . esc_textarea($reg['admin_note'] ?? '') . '</textarea></label>';
    echo '</fieldset>';

    echo '<fieldset><legend>Person</legend>' . $in('first', 'Vorname') . $in('last', 'Nachname') . $in('email', $gift ? 'E-Mail der schenkenden Person' : 'E-Mail', 'email')
        . $in('nationality', 'Nationalität') . $in('club', 'Verein') . $in('hr_id', 'HEMA-Ratings-ID');
    if (swpa_event_emergency($cfg) || !empty($d['ec_name']) || !empty($d['ec_phone'])) {
        echo $in('ec_name', 'Notfallkontakt: Name') . $in('ec_phone', 'Notfallkontakt: Telefon', 'tel');
    }
    if ($cfg['ddhf']) {
        echo '<label><span>' . esc_html($cfg['ddhf_label_de'] ?? 'DDHF') . '</span><select name="ddhf"><option value="">–</option>';
        foreach ($cfg['ddhf'] as $o) {
            echo '<option value="' . esc_attr($o['key']) . '"' . selected($d['ddhf'] ?? '', $o['key'], false) . '>' . esc_html($o['de']) . '</option>';
        }
        echo '</select></label>';
    }
    echo '<label><span>Anmerkung der Person</span><textarea name="note" rows="3">' . esc_textarea($d['note'] ?? '') . '</textarea></label></fieldset>';

    echo '<fieldset><legend>Rechnungsadresse</legend>' . $in('bill_name', 'Name / Firma') . $in('bill_street', 'Straße') . $in('bill_zip', 'PLZ')
        . $in('bill_city', 'Ort') . $in('bill_country', 'Land') . '</fieldset>';
    if ($gift || !empty($cfg['gift'])) {
        echo '<fieldset class="swpa-gift-edit"><legend>Geschenk</legend><input type="hidden" name="gift_form" value="1">'
            . '<label class="swpa-inline"><input type="checkbox" name="gift" value="1"' . checked((bool) $gift, true, false) . '> Geschenkticket (die Person oben ist die beschenkte)</label>'
            . '<label><span>Geschenk von</span><input type="text" name="gift_from" maxlength="' . SWPA_GIFT_FROM_MAX . '" value="' . esc_attr((string) ($gift['from'] ?? '')) . '"></label>'
            . '<label><span>Gruß</span><textarea name="gift_msg" rows="3" maxlength="' . SWPA_GIFT_MSG_MAX . '">' . esc_textarea((string) ($gift['msg'] ?? '')) . '</textarea></label>'
            . '<label><span>Aussehen der Bestätigung</span><select name="gift_design">';
        foreach (SWPA_GIFT_DESIGNS as $k => [$de]) {
            echo '<option value="' . $k . '"' . selected($gift['design'] ?? '', $k, false) . '>' . esc_html($de) . '</option>';
        }
        echo '</select></label><label><span>E-Mail der beschenkten Person (freiwillig)</span><input type="email" name="gift_email" value="' . esc_attr((string) ($gift['email'] ?? '')) . '"></label>'
            . '<p class="description">Leer = alle E-Mails gehen an die schenkende Person. Ausgefüllt = Infos zum Event (E-Mails ohne Anhang und ohne Geldangaben) gehen an die beschenkte Person, Rechnung und Zahlung weiter an die schenkende.</p>'
            . '<label class="swpa-inline"><input type="checkbox" name="gift_checked" value="1"' . checked(!empty($gift['checked']), true, false) . '> Zustimmungen und Foto von der beschenkten Person bestätigt (Foto/Video unten eintragen)</label>';
        if ($gift && ($gift['consent_by'] ?? '') !== '') {
            echo '<p class="swpa-meta">Zustimmungen bei der Anmeldung im Auftrag abgegeben von ' . esc_html($gift['consent_by'])
                . ($gift['consent_at'] !== '' ? ' am ' . esc_html(date_i18n('d.m.Y H:i', strtotime($gift['consent_at']))) : '') . '.</p>';
        }
        if ($gift) {
            echo '<p><a class="button" href="' . esc_url(swpa_admin_gift_pdf_url($reg['id'])) . '">Ticketbestätigung ohne Preis (PDF)</a></p>';
        }
        echo '</fieldset>';
    }
    echo '</div>';

    // items per day
    echo '<fieldset class="swpa-items"><legend>Positionen</legend><div class="swpa-cols">';
    $days = $cfg['days'];
    $days[] = ['key' => '', 'de' => 'Ohne Tag'];
    foreach ($days as $day) {
        $its = array_filter($cfg['items'], fn($it) => $it['day'] === $day['key']);
        if (!$its) {
            continue;
        }
        echo '<div><h4>' . esc_html($day['de']) . '</h4>';
        foreach ($its as $it) {
            echo '<label class="swpa-inline"><input type="checkbox" name="items[]" value="' . esc_attr($it['key']) . '"'
                . checked(in_array($it['key'], $d['items'] ?? [], true), true, false) . '> ' . esc_html(SWPA_GROUPS[$it['group']][0] . ': ' . $it['de'])
                . ' <small>(' . esc_html($it['price'] > 0 ? swpa_money($it['price']) : 'inkl./frei') . ')</small></label>';
        }
        echo '</div>';
    }
    echo '</div></fieldset>';

    // shirts (also after the order deadline); empty rows are ignored
    $sc = swpa_shirt_cfg($cfg);
    $shirts = array_values((array) ($d['shirts'] ?? []));
    if ($sc['on'] || $shirts) {
        $tds = $sc['module'] === 'tds';
        echo '<fieldset class="swpa-items"><legend>Shirts' . ($tds ? ' (TdS-Eventshirt, Unisex Navy)' : '') . '</legend><table class="widefat swpa-shirt-edit"><thead><tr>'
            . ($tds ? '<th>Größe</th><th>Fechter</th><th>Spruch</th><th>Name auf Shirt (nur Spruch 3)</th><th>Preis</th>' : '<th>Schnitt</th><th>Größe</th><th>Text hinten</th><th>Preis</th>') . '</tr></thead><tbody>';
        $allSizes = [];
        foreach ($sc['cuts'] as $c) {
            $allSizes = array_merge($allSizes, $c['sizes']);
        }
        foreach (array_merge($shirts, array_fill(0, 2, ['cut' => '', 'size' => '', 'name' => ''])) as $i => $sh) {
            if ($tds) {
                echo '<tr><td><select name="shirts[' . $i . '][size]"><option value="">–</option>';
                foreach (SWPA_TDS_SIZES as $z) {
                    echo '<option value="' . esc_attr($z) . '"' . selected($sh['size'] ?? '', $z, false) . '>' . esc_html($z) . '</option>';
                }
                echo '</select></td><td><select name="shirts[' . $i . '][fechter]"><option value="">–</option>';
                foreach ([1, 2] as $n) {
                    echo '<option value="' . $n . '"' . selected((int) ($sh['fechter'] ?? 0), $n, false) . '>Fechter ' . $n . '</option>';
                }
                echo '</select></td><td><select name="shirts[' . $i . '][spruch]"><option value="">–</option>';
                foreach ([1, 2, 3] as $n) {
                    echo '<option value="' . $n . '"' . selected((int) ($sh['spruch'] ?? 0), $n, false) . ' title="' . esc_attr(swpa_tds_slogan($n)) . '">Spruch ' . $n . '</option>';
                }
                echo '</select></td><td><input type="text" name="shirts[' . $i . '][name]" value="' . esc_attr($sh['name'] ?? '') . '" maxlength="' . SWPA_TDS_NAME_MAX . '"></td>'
                    . '<td>' . (($sh['size'] ?? '') !== '' ? esc_html(swpa_money(swpa_shirt_price($cfg, $sh))) : '') . '</td></tr>';
                continue;
            }
            echo '<tr><td><select name="shirts[' . $i . '][cut]">';
            foreach ($sc['cuts'] as $c) {
                echo '<option value="' . esc_attr($c['key']) . '"' . selected($sh['cut'], $c['key'], false) . '>' . esc_html($c['de']) . '</option>';
            }
            echo '</select></td><td><input type="text" list="swpa-sizes" name="shirts[' . $i . '][size]" value="' . esc_attr($sh['size']) . '" style="width:6em"></td>'
                . '<td><input type="text" name="shirts[' . $i . '][name]" value="' . esc_attr($sh['name']) . '" maxlength="' . (int) $sc['name_max'] . '"></td>'
                . '<td>' . ($sh['size'] !== '' ? esc_html(swpa_money(swpa_shirt_price($cfg, $sh))) : '') . '</td></tr>';
        }
        echo '</tbody></table><datalist id="swpa-sizes">';
        foreach (array_unique($allSizes) as $z) {
            echo '<option value="' . esc_attr($z) . '">';
        }
        echo '</datalist><p class="description">' . ($tds ? 'Spruch 1: „' . esc_html(swpa_tds_slogan(1)) . '“ · Spruch 2: „' . esc_html(swpa_tds_slogan(2)) . '“ · Spruch 3 mit Namen. ' : '') . 'Größe leeren = Shirt entfernen. Zwei freie Zeilen zum Hinzufügen; nach dem Speichern kommen neue dazu.</p></fieldset>';
    }

    // answers and consents
    echo '<div class="swpa-cols"><fieldset><legend>Fragen</legend>';
    foreach ($cfg['questions'] ?? [] as $q) {
        echo '<label><span>' . esc_html($q['de']) . '</span><select name="answers[' . esc_attr($q['key']) . ']"><option value="">–</option>';
        foreach ($q['options'] as $o) {
            echo '<option value="' . esc_attr($o['key']) . '"' . selected($d['answers'][$q['key']] ?? '', $o['key'], false) . '>' . esc_html($o['de']) . '</option>';
        }
        echo '</select></label>';
    }
    echo '</fieldset><fieldset><legend>Zustimmungen</legend>';
    foreach ($cfg['consents'] as $c) {
        $val = $d['consents'][$c['key']] ?? '';
        if (($c['type'] ?? 'check') === 'yesno') {
            echo '<label><span>' . esc_html(mb_strimwidth($c['de'], 0, 80, '…')) . '</span><select name="consents[' . esc_attr($c['key']) . ']">'
                . '<option value="">–</option><option value="yes"' . selected($val, 'yes', false) . '>ja</option><option value="no"' . selected($val, 'no', false) . '>nein</option></select></label>';
        } else {
            echo '<label class="swpa-inline" title="' . esc_attr($c['de']) . '"><input type="checkbox" name="consents[' . esc_attr($c['key']) . ']" value="1"'
                . checked($val, 'yes', false) . '> ' . esc_html(mb_strimwidth($c['de'], 0, 80, '…')) . '</label>';
        }
    }
    echo '</fieldset></div>';

    echo '<p class="swpa-actions">';
    if ($reg) {
        echo '<label class="swpa-inline"><input type="checkbox" name="no_mail" value="1"> Keine automatische Mail senden (Ticket geändert / storniert)</label><br>';
    }
    if ($reg && $reg['invoice']) {
        echo '<label class="swpa-inline"><input type="checkbox" name="reissue" value="1"> neue Rechnungsnummer vergeben, falls sich der Betrag ändert (alte Rechnung wird aufbewahrt)</label><br>';
    }
    if (!$reg) {
        echo '<label class="swpa-inline"><input type="checkbox" name="send_confirmation" value="1"> Bestätigung per E-Mail senden</label><br>';
    }
    echo '<button class="button button-primary">Speichern</button> ';
    if ($reg) {
        echo '<button class="button" name="resend" value="1">Speichern und Bestätigung erneut senden</button> '
            . '<a class="button" href="' . esc_url(swpa_admin_url('swpa-mail', ['event' => $cfg['id'], 'ids' => $reg['id']])) . '">E-Mail schreiben</a> ';
    }
    echo '<a href="' . esc_url(swpa_admin_url('swpa', ['event' => $cfg['id']])) . '">zurück zur Liste</a></p></form>';
    if ($reg) {
        echo '<form method="post" class="swpa-delete-form" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('swpa_delete_' . $reg['id']);
        echo '<input type="hidden" name="action" value="swpa_delete"><input type="hidden" name="id" value="' . (int) $reg['id'] . '">'
            . '<p><button class="button button-link-delete swpa-delete" data-invoice="' . esc_attr($reg['invoice']['number'] ?? '') . '">Anmeldung endgültig löschen</button> '
            . '<span class="description">Für Testeinträge und doppelte Anmeldungen. Echte Absagen besser stornieren (bleiben in der Liste, Rechnung bleibt erhalten).</span></p></form>';
    }

    if ($reg && $reg['mails']) {
        echo '<h3>Gesendete E-Mails</h3><ul class="swpa-maillog">';
        foreach (array_reverse($reg['mails']) as $m) {
            echo '<li>' . esc_html(wp_date('d.m.Y H:i', strtotime($m['date'])) . ' – ' . $m['subject']) . '</li>';
        }
        echo '</ul>';
    }
    echo '</div>';
}

add_action('admin_post_swpa_save', function () {
    swpa_admin_check();
    check_admin_referer('swpa_save');
    $id = (int) ($_POST['id'] ?? 0);
    $cfg = swpa_event_cfg((int) ($_POST['event'] ?? 0));
    if (!$cfg) {
        wp_die('Event nicht gefunden.');
    }
    $in = wp_unslash($_POST);
    $res = swpa_reg_save_admin($cfg, $id, $in);
    $args = ['event' => $cfg['id']];
    if (!$res['ok']) {
        $args += $id ? ['id' => $id] : ['new' => 1];
        wp_safe_redirect(swpa_admin_url('swpa-edit', $args + ['swpa_err' => implode(' ', $res['errors'])]));
        exit;
    }
    $id = $res['id'];
    $msg = 'Gespeichert.';
    // capacity: admins may overbook, but get a warning
    $counts = swpa_item_counts($cfg['id']);
    $over = [];
    foreach (swpa_reg_get($id)['data']['items'] ?? [] as $k) {
        $it = swpa_item($cfg, $k);
        if ($it && $it['cap'] > 0 && ($counts[$k] ?? 0) > $it['cap']) {
            $over[] = swpa_admin_item_label($cfg, $it) . ' (' . $counts[$k] . '/' . $it['cap'] . ')';
        }
    }
    if ($over) {
        $msg .= ' Achtung, überbucht: ' . implode(', ', $over) . '.';
    }
    $reg = swpa_reg_get($id);
    if ($res['changed_total'] && !empty($_POST['reissue'])) {
        $inv = swpa_invoice_reissue($id, $res['old_total']);
        $msg .= ' Neue Rechnung ' . ($inv['number'] ?? '') . '.';
    } elseif (!$reg['invoice'] && $reg['total'] > 0) {
        $inv = swpa_invoice_create($id);
        $msg .= ' Rechnung ' . ($inv['number'] ?? '') . ' angelegt.';
    } elseif ($res['changed_total']) {
        $msg .= ' Hinweis: Betrag geändert, Rechnungsnummer bleibt gleich.';
    }
    if (!empty($_POST['resend']) || !empty($_POST['send_confirmation'])) {
        swpa_mail_confirmation($id);
        swpa_reg_log_mail($id, 'Bestätigung');
        $msg .= ' Bestätigung gesendet.';
    }
    wp_safe_redirect(swpa_admin_url('swpa-edit', $args + ['id' => $id, 'swpa_msg' => $msg]));
    exit;
});

/* ---------- invoice PDF ---------- */

add_action('admin_post_swpa_pdf', function () {
    swpa_admin_check();
    $id = (int) ($_GET['id'] ?? 0);
    check_admin_referer('swpa_pdf_' . $id);
    $reg = swpa_reg_get($id);
    $pdf = swpa_invoice_pdf($id);
    if (!$reg || $pdf === null) {
        wp_die('Keine Rechnung vorhanden.');
    }
    nocache_headers();
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Rechnung-' . sanitize_file_name($reg['invoice']['number']) . '.pdf"');
    echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- binary PDF
    exit;
});

/* ---------- CSV export ---------- */

add_action('admin_post_swpa_csv', function () {
    swpa_admin_check();
    check_admin_referer('swpa_csv');
    $cfg = swpa_event_cfg((int) ($_GET['event'] ?? 0));
    if (!$cfg) {
        wp_die('Event nicht gefunden.');
    }
    $head = ['ID', 'Rechnung', 'Angemeldet', 'Status', 'Typ', 'Vorname', 'Nachname', 'E-Mail', 'Nationalität', 'Verein',
             $cfg['ddhf_label_de'] ?? 'DDHF', 'HEMA-Ratings-ID'];
    foreach ($cfg['items'] as $it) {
        $head[] = swpa_admin_item_label($cfg, $it);
    }
    foreach ($cfg['questions'] ?? [] as $q) {
        $head[] = $q['de'];
    }
    foreach ($cfg['consents'] as $c) {
        $head[] = 'Zustimmung: ' . mb_strimwidth($c['de'], 0, 40, '…');
    }
    array_push($head, 'Shirts', 'Notfallkontakt', 'Notfalltelefon', 'Rabattcode', 'Zahlung', 'Betrag', 'Bezahlt', 'Check-in', 'Rechnungsname', 'Straße', 'PLZ', 'Ort', 'Land', 'Anmerkung', 'Interne Notiz', 'Sprache', 'Rollen', 'Zahlstatus', 'Eingegangen (Bank)', 'Rest offen', 'Zahlungsfrist');
    $gifts = swpa_admin_has_gifts($cfg);
    if ($gifts) {   // at the end, so that the other columns stay where they are; "E-Mail" is then the giver's address
        array_push($head, 'Geschenk', 'Geschenk von', 'Gruß', 'E-Mail beschenkte Person', 'Zustimmungen durch', 'Zustimmungen am', 'Geschenk: beim Check-in bestätigt');
    }
    $paySums = swpa_pay_alloc_sums();
    $rows = [$head];
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        $r = swpa_reg_get($id);
        $d = $r['data'];
        $row = [$r['id'], $r['invoice']['number'] ?? '', $r['created'], SWPA_STATUS[$r['status']] ?? $r['status'], SWPA_TYPES[$r['type']] ?? $r['type'],
                $d['first'] ?? '', $d['last'] ?? '', $d['email'] ?? '', $d['nationality'] ?? '', $d['club'] ?? '',
                swpa_option_label($cfg['ddhf'], (string) ($d['ddhf'] ?? ''), 'de'), $d['hr_id'] ?? ''];
        foreach ($cfg['items'] as $it) {
            $row[] = in_array($it['key'], $d['items'] ?? [], true) ? 'x' : '';
        }
        foreach ($cfg['questions'] ?? [] as $q) {
            $row[] = swpa_option_label($q['options'], (string) ($d['answers'][$q['key']] ?? ''), 'de');
        }
        foreach ($cfg['consents'] as $c) {
            $row[] = ['yes' => 'ja', 'no' => 'nein'][$d['consents'][$c['key']] ?? ''] ?? '';
        }
        array_push($row, implode(' | ', array_map(fn($sh) => swpa_shirt_label($cfg, (array) $sh, 'de'), (array) ($d['shirts'] ?? []))),
                   $d['ec_name'] ?? '', $d['ec_phone'] ?? '', $d['discount']['code'] ?? '', ($d['payment'] ?? '') === 'cash' ? 'bar' : 'Überweisung', number_format($r['total'], 2, ',', ''),
                   $r['paid'] ? 'ja' : 'nein', $r['checkin'] ? 'ja' : 'nein', $d['bill_name'] ?? '', $d['bill_street'] ?? '',
                   $d['bill_zip'] ?? '', $d['bill_city'] ?? '', $d['bill_country'] ?? '', $d['note'] ?? '', $r['admin_note'], $r['lang'], swpa_role_labels(swpa_reg_roles($cfg, $r)));
        $ps = swpa_pay_state($r, $paySums[$id] ?? 0);
        array_push($row, swpa_pay_state_word($ps), number_format($ps['alloc'] / 100, 2, ',', ''), number_format($ps['rest'] / 100, 2, ',', ''),
                   !empty($ps['due']) ? wp_date('d.m.Y', $ps['due']) : '');
        if ($gifts) {
            $g = swpa_gift($r);
            array_push($row, $g ? 'ja' : '', $g['from'] ?? '', $g['msg'] ?? '', $g['email'] ?? '', $g['consent_by'] ?? '', $g['consent_at'] ?? '',
                       $g ? (!empty($g['checked']) ? 'ja' : 'nein') : '');
        }
        $rows[] = $row;
    }
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="anmeldungen-' . sanitize_file_name($cfg['slug'] ?: (string) $cfg['id']) . '-' . wp_date('Ymd-Hi') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        // neutralise spreadsheet formulas in user input
        $row = array_map(fn($c) => is_string($c) && $c !== '' && in_array($c[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $c : $c, $row);
        fputcsv($out, $row, ';', '"', '');
    }
    fclose($out);
    exit;
});

/* ---------- shirts (collective order) ---------- */

/** All shirts of active registrations: rows with registration, cut, size, text. */
function swpa_shirt_rows(array $cfg, bool $with_cancelled = false): array {
    $rows = [];
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        $r = swpa_reg_get($id);
        if (!$r || (!$with_cancelled && $r['status'] === 'cancelled')) {
            continue;
        }
        foreach (array_values((array) ($r['data']['shirts'] ?? [])) as $i => $sh) {
            $cut = swpa_shirt_cut($cfg, (string) ($sh['cut'] ?? ''));
            $rows[] = ['reg' => $r, 'n' => $i + 1, 'cut' => $cut ? $cut['de'] : (string) ($sh['cut'] ?? ''), 'cut_key' => (string) ($sh['cut'] ?? ''),
                       'size' => (string) ($sh['size'] ?? ''), 'name' => (string) ($sh['name'] ?? ''), 'price' => swpa_shirt_price($cfg, (array) $sh),
                       'fechter' => (int) ($sh['fechter'] ?? 0), 'spruch' => (int) ($sh['spruch'] ?? 0)];
        }
    }
    return $rows;
}

function swpa_admin_shirts_page(): void {
    swpa_admin_check();
    $cfg = swpa_admin_event();
    echo '<div class="wrap swpa-admin"><h1 class="wp-heading-inline">Shirts</h1>';
    if (!$cfg) {
        echo '<p>Noch kein Event angelegt.</p></div>';
        return;
    }
    $isTds = swpa_shirt_is_tds($cfg);
    if ($isTds) {
        echo ' <a class="page-title-action" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=swpa_shirts_csv&format=print&event=' . $cfg['id']), 'swpa_shirts_csv')) . '">CSV für CamarellArts (Druck)</a>';
    }
    echo ' <a class="page-title-action" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=swpa_shirts_csv&event=' . $cfg['id']), 'swpa_shirts_csv')) . '">CSV-Übersicht</a>';
    swpa_admin_event_select($cfg, 'swpa-shirts');
    $sc = swpa_shirt_cfg($cfg);
    $until = swpa_shirt_until_ts($cfg);
    echo '<p>' . ($sc['on'] ? 'Shirt-Bestellung im Formular ' . (swpa_shirt_open($cfg) ? '<strong>offen</strong>' : '<strong>geschlossen</strong>') : 'Shirt im Formular <strong>nicht angeboten</strong>')
        . ($until ? ' · bestellbar bis ' . esc_html(wp_date('d.m.Y', $until)) : '') . ' · <a href="' . esc_url(swpa_admin_url('swpa-events', ['edit' => $cfg['id']]) . '#swpa-shirt') . '">Einstellungen im Event</a>. '
        . 'Nur aktive Anmeldungen (stornierte nicht).</p>';
    $rows = swpa_shirt_rows($cfg);
    if (!$rows) {
        echo '<p>Noch keine Shirts bestellt.</p></div>';
        return;
    }
    // counts per cut and size
    $count = [];
    $sizes = [];
    foreach ($sc['cuts'] as $c) {
        $sizes[$c['key']] = $c['sizes'];
    }
    foreach ($rows as $r) {
        $count[$r['cut_key']][$r['size']] = ($count[$r['cut_key']][$r['size']] ?? 0) + 1;
        if (!in_array($r['size'], $sizes[$r['cut_key']] ?? [], true)) {
            $sizes[$r['cut_key']][] = $r['size'];
        }
    }
    $named = count(array_filter($rows, fn($r) => $r['name'] !== ''));
    $paid = count(array_filter($rows, fn($r) => $r['reg']['paid']));
    echo '<div class="swpa-stats"><div class="swpa-card"><h3>Stückzahlen</h3><table class="widefat"><tbody>';
    foreach ($sizes as $ck => $zs) {
        if (empty($count[$ck])) {
            continue;
        }
        $cut = swpa_shirt_cut($cfg, $ck);
        $parts = [];
        foreach ($zs as $z) {
            if (!empty($count[$ck][$z])) {
                $parts[] = esc_html($z) . ': <strong>' . (int) $count[$ck][$z] . '</strong>';
            }
        }
        echo '<tr><th>' . esc_html($cut ? $cut['de'] : $ck) . '</th><td>' . implode(' · ', $parts) . ' <small>(' . array_sum($count[$ck]) . ')</small></td></tr>';
    }
    echo '<tr><th>Gesamt</th><td><strong>' . count($rows) . '</strong> Shirts, davon ' . $named . ' mit Text · ' . $paid . ' bezahlt</td></tr></tbody></table></div></div>';
    if ($isTds) {
        $by = ['fechter' => [], 'spruch' => []];
        foreach ($rows as $r) {
            $by['fechter'][$r['fechter']] = ($by['fechter'][$r['fechter']] ?? 0) + 1;
            $by['spruch'][$r['spruch']] = ($by['spruch'][$r['spruch']] ?? 0) + 1;
        }
        ksort($by['fechter']);
        ksort($by['spruch']);
        echo '<p><strong>Fechter:</strong> ' . implode(' · ', array_map(fn($k, $n) => "Fechter $k: <strong>$n</strong>", array_keys($by['fechter']), $by['fechter']))
            . ' &nbsp; <strong>Spruch:</strong> ' . implode(' · ', array_map(fn($k, $n) => "Spruch $k: <strong>$n</strong>", array_keys($by['spruch']), $by['spruch']))
            . ' <span class="description">(Testanmeldungen sind in der Druck-CSV nicht enthalten)</span></p>';
    }
    echo '<table class="widefat striped swpa-list"><thead><tr><th>Rechnung</th><th>Name</th><th>Verein</th>'
        . ($isTds ? '<th>Größe</th><th>Fechter</th><th>Spruch</th><th>Name auf Shirt</th>' : '<th>Schnitt</th><th>Größe</th><th>Text hinten</th>') . '<th>Preis</th><th>Bezahlt</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $reg = $r['reg'];
        $d = $reg['data'];
        echo '<tr><td>' . esc_html($reg['invoice']['number'] ?? '–') . '</td>'
            . '<td><a href="' . esc_url(swpa_admin_url('swpa-edit', ['id' => $reg['id'], 'event' => $cfg['id']])) . '">' . esc_html(($d['last'] ?? '') . ', ' . ($d['first'] ?? '')) . '</a>'
            . (!empty($reg['test']) ? ' <span class="swpa-test-tag">TEST</span>' : '') . '</td>'
            . '<td>' . esc_html($d['club'] ?? '') . '</td>'
            . ($isTds ? '<td><strong>' . esc_html($r['size']) . '</strong></td><td>' . (int) $r['fechter'] . '</td><td>' . (int) $r['spruch'] . '</td><td>' . esc_html($r['name']) . '</td>'
                      : '<td>' . esc_html($r['cut']) . '</td><td><strong>' . esc_html($r['size']) . '</strong></td><td>' . esc_html($r['name']) . '</td>')
            . '<td>' . esc_html(swpa_money($r['price'])) . '</td><td>' . ($reg['paid'] ? 'ja' : 'nein') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

/** Overview CSV (also for the generic shirt). */
function swpa_shirts_overview_rows(array $cfg): array {
    $tds = swpa_shirt_is_tds($cfg);
    $rows = [array_merge(['Rechnung', 'Nachname', 'Vorname', 'Verein', 'E-Mail', 'Schnitt', 'Größe'],
        $tds ? ['Fechter', 'Spruch', 'Name auf Shirt'] : ['Text hinten'], ['Preis', 'Bezahlt', 'Test'])];
    foreach (swpa_shirt_rows($cfg) as $r) {
        $d = $r['reg']['data'];
        $rows[] = array_merge([$r['reg']['invoice']['number'] ?? '', $d['last'] ?? '', $d['first'] ?? '', $d['club'] ?? '',
            swpa_gift($r['reg']) ? (swpa_reg_participant_email($r['reg']) ?: ($d['email'] ?? '') . ' (schenkende Person)') : ($d['email'] ?? ''), $r['cut'], $r['size']],
            $tds ? [$r['fechter'], $r['spruch'], $r['spruch'] === 3 ? $r['name'] : ''] : [$r['name']],
            [number_format($r['price'], 2, ',', ''), $r['reg']['paid'] ? 'ja' : 'nein', !empty($r['reg']['test']) ? 'ja' : '']);
    }
    return $rows;
}

/**
 * Print CSV for CamarellArts: header exactly "Anmeldung;Teilnehmer;Schnitt;Größe;Anzahl;Fechter;Spruch;Name auf Shirt;Status",
 * one line per shirt; Anmeldung = registration id, Status = bezahlt | offen; cancelled and test registrations are left out.
 */
function swpa_shirts_print_rows(array $cfg): array {
    $rows = [['Anmeldung', 'Teilnehmer', 'Schnitt', 'Größe', 'Anzahl', 'Fechter', 'Spruch', 'Name auf Shirt', 'Status']];
    foreach (swpa_shirt_rows($cfg) as $r) {
        if (!empty($r['reg']['test'])) {
            continue;
        }
        $d = $r['reg']['data'];
        $rows[] = [$r['reg']['id'], trim(($d['first'] ?? '') . ' ' . ($d['last'] ?? '')), 'Unisex', $r['size'], 1, $r['fechter'], $r['spruch'],
                   $r['spruch'] === 3 ? $r['name'] : '', $r['reg']['paid'] ? 'bezahlt' : 'offen'];
    }
    return $rows;
}

add_action('admin_post_swpa_shirts_csv', function () {
    swpa_admin_check();
    check_admin_referer('swpa_shirts_csv');
    $cfg = swpa_event_cfg((int) ($_GET['event'] ?? 0));
    if (!$cfg) {
        wp_die('Event nicht gefunden.');
    }
    $print = ($_GET['format'] ?? '') === 'print' && swpa_shirt_is_tds($cfg);
    if ($print) {
        // exactly the format CamarellArts expects: one line per shirt, no cancelled and no test registrations
        $rows = swpa_shirts_print_rows($cfg);
    } else {
        $rows = swpa_shirts_overview_rows($cfg);
    }
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . ($print ? 'shirts-druck-' : 'shirts-') . sanitize_file_name($cfg['slug'] ?: (string) $cfg['id']) . '-' . wp_date('Ymd-Hi') . '.csv"');
    $out = fopen('php://output', 'w');
    if (!$print) {
        fwrite($out, "\xEF\xBB\xBF");   // Excel; the print CSV is plain UTF-8 for CamarellArts' script
    }
    foreach ($rows as $i => $row) {
        // formula injection guard; in the print CSV only the free-text participant column (the shirt name is restricted to letters, digits and . , ' - &)
        $row = array_map(fn($c, $k) => (!$print || $k === 1) && $i > 0 && is_string($c) && $c !== '' && in_array($c[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $c : $c, $row, array_keys($row));
        fputcsv($out, $row, ';', '"', '');
    }
    fclose($out);
    exit;
});

/* ---------- e-mails ---------- */

/** Templates for the mail page: key => [subject, body, attach]. */
function swpa_mail_presets(): array {
    return array_map(fn($t) => [$t['subject'], $t['body'], $t['attach']], swpa_mail_templates());
}

/** Recipients for the mail page: explicit ids or a filter ('all', 'unpaid', 'item:KEY', 'type:KEY', 'role:KEY'). */
function swpa_mail_recipients(array $cfg, string $mode, array $ids): array {
    $out = [];
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        $r = swpa_reg_get($id);
        if ($mode === 'ids') {
            if (in_array($id, $ids, true)) {
                $out[] = $r;
            }
            continue;
        }
        if ($r['status'] === 'cancelled') {
            continue;
        }
        $ok = match (true) {
            $mode === 'all' => true,
            $mode === 'unpaid' => !$r['paid'] && $r['total'] > 0,
            str_starts_with($mode, 'item:') => in_array(substr($mode, 5), $r['data']['items'] ?? [], true),
            str_starts_with($mode, 'role:') => in_array(substr($mode, 5), swpa_reg_roles($cfg, $r), true),
            str_starts_with($mode, 'type:') => $r['type'] === substr($mode, 5),
            default => false,
        };
        if ($ok) {
            $out[] = $r;
        }
    }
    return $out;
}

function swpa_admin_mail_page(): void {
    swpa_admin_check();
    $cfg = swpa_admin_event();
    echo '<div class="wrap swpa-admin"><h1>E-Mails</h1>';
    if (!$cfg) {
        echo '<p>Noch kein Event angelegt.</p></div>';
        return;
    }
    swpa_admin_notice();
    swpa_admin_event_select($cfg, 'swpa-mail');
    $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_REQUEST['ids'] ?? '')))));
    $mode = sanitize_text_field(wp_unslash((string) ($_REQUEST['mode'] ?? ($ids ? 'ids' : 'all'))));
    $preset = sanitize_key((string) ($_GET['preset'] ?? ''));
    $subject = isset($_POST['subject']) ? sanitize_text_field(wp_unslash((string) $_POST['subject'])) : (swpa_mail_presets()[$preset][0] ?? '');
    $body = isset($_POST['body']) ? sanitize_textarea_field(wp_unslash((string) $_POST['body'])) : (swpa_mail_presets()[$preset][1] ?? '');
    $attach = isset($_POST['subject']) ? !empty($_POST['attach']) : !empty(swpa_mail_presets()[$preset][2]);
    $preview = !empty($_POST['preview']);
    if ($preview) {
        check_admin_referer('swpa_mail');
    }
    $rcpt = swpa_mail_recipients($cfg, $mode, $ids);

    $links = [];
    foreach (swpa_mail_templates() as $k => $t) {
        $links[] = '<a href="' . esc_url(swpa_admin_url('swpa-mail', ['event' => $cfg['id'], 'preset' => $k, 'mode' => $k === 'reminder' ? 'unpaid' : $mode, 'ids' => implode(',', $ids)])) . '">'
            . esc_html($t['name']) . ($t['trigger'] !== '' ? ' (läuft automatisch)' : '') . '</a>';
    }
    echo '<p>Vorlage laden: ' . implode(' · ', $links) . ' · <a href="' . esc_url(swpa_admin_url('swpa-mailtpl')) . '"><strong>Vorlagen bearbeiten / neue anlegen</strong></a></p>'
        . '<p class="description">Platzhalter: ' . esc_html(SWPA_MAIL_HELP) . '. Text auf Deutsch, dann eine Zeile <code>####</code>, dann Englisch – jede Person bekommt ihre Sprache.</p>';
    echo '<form method="post" action="' . esc_url(swpa_admin_url('swpa-mail', ['event' => $cfg['id']])) . '" class="swpa-mail">';
    wp_nonce_field('swpa_mail');
    echo '<input type="hidden" name="ids" value="' . esc_attr(implode(',', $ids)) . '">';
    echo '<label><span>Empfänger*innen</span><select name="mode">';
    $modes = ['all' => 'alle aktiven Tickets', 'unpaid' => 'alle unbezahlten'];
    if ($ids) {
        $modes = ['ids' => count($ids) . ' ausgewählte Tickets'] + $modes;
    }
    foreach (SWPA_TYPES as $k => $l) {
        $modes["type:$k"] = "Typ: $l";
    }
    foreach (SWPA_ROLES as $k => $l) {
        $modes["role:$k"] = "Rolle: $l";
    }
    foreach ($cfg['items'] as $it) {
        $modes['item:' . $it['key']] = 'Position: ' . swpa_admin_item_label($cfg, $it);
    }
    foreach ($modes as $k => $l) {
        echo '<option value="' . esc_attr($k) . '"' . selected($mode, $k, false) . '>' . esc_html($l) . '</option>';
    }
    echo '</select></label>';
    echo '<label><span>Betreff</span><input type="text" name="subject" value="' . esc_attr($subject) . '" required></label>';
    echo '<label><span>Text</span><textarea name="body" rows="14" required>' . esc_textarea($body) . '</textarea></label>';
    echo '<p class="description">Platzhalter: {vorname} {nachname} {betrag} {rechnung} {event}. Jede Person bekommt eine eigene E-Mail.</p>';
    echo '<label class="swpa-inline"><input type="checkbox" name="attach" value="1"' . checked($attach, true, false) . '> Rechnung als PDF anhängen (wenn vorhanden)</label>';
    echo '<p><button class="button" name="preview" value="1">Empfänger*innen anzeigen</button> ';
    if ($preview && $rcpt) {
        echo '<button class="button button-primary" formaction="' . esc_url(admin_url('admin-post.php')) . '" name="action" value="swpa_mail_send" '
            . 'onclick="return confirm(\'E-Mail an ' . count($rcpt) . ' Personen senden?\')">An ' . count($rcpt) . ' Personen senden</button>';
    }
    echo '</p><input type="hidden" name="event" value="' . (int) $cfg['id'] . '"></form>';
    if ($preview) {
        echo '<h3>' . count($rcpt) . ' Empfänger*innen</h3><ul class="swpa-rcpt">';
        $event_info = !$attach && $mode !== 'unpaid';   // gifts: only such mails may go to the gifted person
        foreach ($rcpt as $r) {
            [$to] = swpa_mail_render($subject, $body, $cfg, $r, $event_info);
            $note = swpa_gift($r) ? ($to === $r['data']['email'] ? ' (Geschenk: an die schenkende Person)' : ' (Geschenk: an die beschenkte Person)') : '';
            echo '<li>' . esc_html("{$r['data']['first']} {$r['data']['last']} <$to>$note") . '</li>';
        }
        echo '</ul>';
        if ($rcpt) {
            [, $s1, $b1] = swpa_mail_render($subject, $body, $cfg, $rcpt[0], $event_info);
            echo '<h3>Vorschau (erste Person)</h3><pre class="swpa-preview">' . esc_html($s1 . "\n\n" . $b1) . '</pre>';
        }
    }
    echo '</div>';
}

add_action('admin_post_swpa_mail_send', function () {
    swpa_admin_check();
    check_admin_referer('swpa_mail');
    $cfg = swpa_event_cfg((int) ($_POST['event'] ?? 0));
    if (!$cfg) {
        wp_die('Event nicht gefunden.');
    }
    $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? '')))));
    $mode = sanitize_text_field(wp_unslash((string) ($_POST['mode'] ?? 'all')));
    $subject = sanitize_text_field(wp_unslash((string) ($_POST['subject'] ?? '')));
    $body = sanitize_textarea_field(wp_unslash((string) ($_POST['body'] ?? '')));
    if ($subject === '' || $body === '') {
        wp_safe_redirect(swpa_admin_url('swpa-mail', ['event' => $cfg['id'], 'swpa_err' => 'Betreff und Text fehlen.']));
        exit;
    }
    $set = swpa_settings();
    $headers = swpa_mail_headers();
    $sent = 0;
    $fail = 0;
    foreach (swpa_mail_recipients($cfg, $mode, $ids) as $r) {
        $files = [];
        if (!empty($_POST['attach']) && $r['invoice']) {
            $files[] = swpa_invoice_pdf_file($r['id']);
        }
        [$to, $subj, $text] = swpa_mail_render($subject, $body, $cfg, $r, empty($_POST['attach']) && $mode !== 'unpaid');
        $ok = wp_mail($to, $subj, $text, $headers, array_filter($files));
        foreach (array_filter($files) as $f) {
            @unlink($f);
            @rmdir(dirname($f));
        }
        if ($ok) {
            swpa_reg_log_mail($r['id'], $subj);
            $sent++;
        } else {
            $fail++;
        }
    }
    wp_safe_redirect(swpa_admin_url('swpa-mail', ['event' => $cfg['id'], 'swpa_msg' => "$sent E-Mails gesendet" . ($fail ? ", $fail fehlgeschlagen" : '') . '.']));
    exit;
});

/* ---------- settings ---------- */

function swpa_admin_settings_page(): void {
    swpa_admin_check();
    $s = swpa_settings();
    wp_enqueue_media();
    echo '<div class="wrap swpa-admin"><h1>Einstellungen</h1>';
    swpa_admin_notice();
    echo '<p><a class="button" target="_blank" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=swpa_sample_pdf'), 'swpa_sample_pdf'))
        . '">Muster-Rechnung (PDF) ansehen</a> <span class="description">zeigt den Briefkopf mit den gespeicherten Einstellungen (Beispieldaten, nichts wird gespeichert).</span></p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-settings">';
    wp_nonce_field('swpa_settings');
    echo '<input type="hidden" name="action" value="swpa_settings"><table class="form-table">';
    foreach (SWPA_SETTING_FIELDS as $k => [$label, $type]) {
        echo '<tr><th><label for="swpa-' . $k . '">' . esc_html($label) . '</label></th><td>';
        if ($type === 'textarea' || $type === 'mailbody') {
            echo '<textarea id="swpa-' . $k . '" name="' . $k . '" rows="' . ($type === 'mailbody' ? 16 : 3) . '" class="large-text">' . esc_textarea($s[$k]) . '</textarea>';
            if ($type === 'mailbody') {
                echo '<p class="description">Platzhalter: ' . esc_html(SWPA_MAIL_HELP) . '</p>';
            }
        } elseif ($type === 'checkbox') {
            echo '<label><input id="swpa-' . $k . '" type="checkbox" name="' . $k . '" value="1"' . checked($s[$k], '1', false) . '> ja</label>';
        } elseif ($type === 'media') {
            $img = (int) $s[$k] ? wp_get_attachment_image_url((int) $s[$k], 'medium') : '';
            echo '<div class="swpa-media"><input id="swpa-' . $k . '" type="hidden" name="' . $k . '" value="' . esc_attr($s[$k]) . '">'
                . '<img src="' . esc_url((string) $img) . '" alt="" style="max-height:60px;max-width:300px;vertical-align:middle;margin-right:8px' . ($img ? '' : ';display:none') . '">'
                . '<button type="button" class="button swpa-media-pick">Bild wählen</button> <button type="button" class="button-link swpa-media-clear">entfernen</button>'
                . '<p class="description">PNG oder JPG aus der Mediathek.</p></div>';
        } else {
            echo '<input id="swpa-' . $k . '" type="' . ($type === 'email' ? 'email' : 'text') . '" name="' . $k . '" value="' . esc_attr($s[$k]) . '" class="regular-text">';
        }
        echo '</td></tr>';
    }
    echo '</table><p><button class="button button-primary">Speichern</button></p></form></div>';
    ?>
<script>
document.querySelectorAll('.swpa-media').forEach(function (box) {
  var input = box.querySelector('input'), img = box.querySelector('img');
  box.querySelector('.swpa-media-pick').addEventListener('click', function () {
    var frame = wp.media({ title: 'Bild wählen', library: { type: ['image/png', 'image/jpeg'] }, multiple: false });
    frame.on('select', function () {
      var a = frame.state().get('selection').first().toJSON();
      input.value = a.id;
      img.src = (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url);
      img.style.display = '';
    });
    frame.open();
  });
  box.querySelector('.swpa-media-clear').addEventListener('click', function () { input.value = ''; img.style.display = 'none'; });
});
</script>
<?php
}

add_action('admin_post_swpa_sample_pdf', function () {
    swpa_admin_check();
    check_admin_referer('swpa_sample_pdf');
    $pdf = swpa_invoice_sample_pdf();
    nocache_headers();
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Muster-Rechnung.pdf"');
    echo $pdf;
    exit;
});

add_action('admin_post_swpa_settings', function () {
    swpa_admin_check();
    check_admin_referer('swpa_settings');
    swpa_settings_save($_POST);
    wp_safe_redirect(swpa_admin_url('swpa-settings', ['swpa_msg' => 'Einstellungen gespeichert.']));
    exit;
});
