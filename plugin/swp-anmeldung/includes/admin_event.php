<?php
/* Backend: event list and event editor (page=swpa-events). The menu entry is registered in admin.php. */

defined('ABSPATH') || exit;

add_action('admin_post_swpa_event_save', 'swpa_admin_event_save');
add_action('admin_post_swpa_event_new', 'swpa_admin_event_new');
add_action('admin_post_swpa_event_dup', 'swpa_admin_event_dup');
add_action('admin_post_swpa_event_seed', 'swpa_admin_event_seed');
add_action('admin_post_swpa_event_consents', 'swpa_admin_event_consents');
add_action('admin_post_swpa_event_items', 'swpa_admin_event_items');
add_action('admin_post_swpa_event_delete', 'swpa_admin_event_delete');
add_action('admin_post_swpa_event_mode', 'swpa_admin_event_mode');
add_action('admin_post_swpa_event_purge', 'swpa_admin_event_purge');
add_action('admin_post_swpa_event_pages', 'swpa_admin_event_pages');
add_action('admin_post_swpa_event_deltests', 'swpa_admin_event_deltests');
add_action('admin_notices', 'swpa_admin_purge_notice');

function swpa_admin_events_url(array $args = []): string {
    return add_query_arg($args, admin_url('admin.php?page=swpa-events'));
}

function swpa_admin_event_guard(string $action): void {
    if (!current_user_can(SWPA_CAP)) {
        wp_die('Keine Berechtigung.', 403);
    }
    check_admin_referer($action);
}

const SWPA_EVENT_MSGS = [
    'saved'    => ['success', 'Event gespeichert.'],
    'created'  => ['success', 'Neues Event angelegt. Bitte Kurzname, Titel und Termine eintragen und speichern.'],
    'dup'      => ['success', 'Event dupliziert (inaktiv). Bitte Kurzname, Titel und Termine anpassen.'],
    'seeded'   => ['success', 'Torneo di Spada 2027 angelegt (inaktiv). Preise und Texte prüfen, dann „Anmeldung aktiv“ setzen.'],
    'slug'     => ['error', 'Der Kurzname ist schon bei einem anderen Event vergeben – der alte Kurzname wurde behalten.'],
    'noslug'   => ['error', 'Bitte einen Kurznamen angeben (z.B. tds-2027).'],
    'notfound' => ['error', 'Event nicht gefunden.'],
    'consents' => ['success', 'Zustimmungen aus der aktuellen Vorlage übernommen. Bitte Texte und Links prüfen (z.B. Code of Conduct, Stornofrist).'],
    'items'    => ['success', 'Positionen aus der aktuellen Vorlage übernommen. Bitte Preise, Plätze und Texte prüfen.'],
    'itemsused'=> ['error', 'Es gibt schon Anmeldungen zu diesem Event – Positionen bitte von Hand ändern (Anmeldungen verweisen auf die Positionen).'],
    'evdeleted'=> ['success', 'Event gelöscht.'],
    'evactive' => ['error', 'Ein aktives Event lässt sich nicht löschen. Erst „Anmeldung aktiv“ abschalten und speichern.'],
    'mode'     => ['success', 'Anmeldestatus geändert.'],
    'evconfirm'=> ['error', 'Nicht gelöscht: Der eingetippte Kurzname stimmte nicht.'],
    'purged'   => ['success', 'Anmeldedaten gelöscht.'],
    'pages'    => ['success', 'Anmeldeseiten (DE und EN) angelegt und veröffentlicht. Den Anmeldebutton der Event-Seite auf diese Seiten verlinken.'],
    'pagesok'  => ['success', 'Die Anmeldeseiten gibt es schon.'],
    'deltests' => ['success', 'Testanmeldungen gelöscht.'],
    'noslugp'  => ['error', 'Bitte zuerst einen Kurznamen für das Event eintragen und speichern.'],
    'nopurge'  => ['error', 'Löschen ist erst nach dem Event möglich (letzten Eventtag eintragen).'],
];

/** How often items, question options and DDHF options were chosen (active registrations). */
function swpa_admin_event_usage(int $event_id): array {
    $u = ['items' => [], 'options' => [], 'ddhf' => [], 'total' => 0];
    foreach (swpa_reg_ids($event_id) as $rid) {
        if (get_post_meta($rid, '_swpa_status', true) === 'cancelled') {
            continue;
        }
        $u['total']++;
        $d = get_post_meta($rid, '_swpa_data', true);
        $d = is_array($d) ? $d : [];
        foreach ((array) ($d['items'] ?? []) as $k) {
            $u['items'][$k] = ($u['items'][$k] ?? 0) + 1;
        }
        foreach ((array) ($d['answers'] ?? []) as $q => $o) {
            $u['options'][$q][$o] = ($u['options'][$q][$o] ?? 0) + 1;
        }
        if (!empty($d['ddhf'])) {
            $u['ddhf'][$d['ddhf']] = ($u['ddhf'][$d['ddhf']] ?? 0) + 1;
        }
    }
    return $u;
}

/* ---------------------------------------------------------------- actions */

function swpa_admin_event_new(): void {
    swpa_admin_event_guard('swpa_event_new');
    $cfg = swpa_event_template();
    $cfg['title_de'] = 'Neues Event';
    $id = swpa_event_store(0, $cfg);
    wp_safe_redirect(swpa_admin_events_url($id ? ['edit' => $id, 'msg' => 'created'] : ['msg' => 'notfound']));
    exit;
}

function swpa_admin_event_dup(): void {
    swpa_admin_event_guard('swpa_event_dup');
    $src = swpa_event_cfg((int) ($_GET['id'] ?? 0));
    if (!$src) {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'notfound']));
        exit;
    }
    $cfg = swpa_event_fresh_keys($src);
    $cfg['title_de'] .= ' (Kopie)';
    $cfg['active'] = false;
    $base = $cfg['slug'] !== '' ? $cfg['slug'] : 'event';
    for ($n = 2; !swpa_event_slug_free($cfg['slug'] = "$base-kopie" . ($n > 2 ? "-$n" : '')); $n++) {
    }
    $id = swpa_event_store(0, $cfg);
    wp_safe_redirect(swpa_admin_events_url(['edit' => $id, 'msg' => 'dup']));
    exit;
}

function swpa_admin_event_seed(): void {
    swpa_admin_event_guard('swpa_event_seed');
    $id = swpa_event_seed_tds2027();
    wp_safe_redirect(swpa_admin_events_url(['edit' => $id, 'msg' => 'seeded']));
    exit;
}

function swpa_admin_event_consents(): void {
    swpa_admin_event_guard('swpa_event_consents');
    $id = (int) ($_POST['event_id'] ?? 0);
    $ok = swpa_event_consents_from_template($id);
    wp_safe_redirect(swpa_admin_events_url($ok ? ['edit' => $id, 'msg' => 'consents'] : ['msg' => 'notfound']) . '#swpa-rep-consents');
    exit;
}

function swpa_admin_event_items(): void {
    swpa_admin_event_guard('swpa_event_items');
    $id = (int) ($_POST['event_id'] ?? 0);
    $msg = swpa_event_items_from_template($id);
    wp_safe_redirect(swpa_admin_events_url($msg === 'notfound' ? ['msg' => 'notfound'] : ['edit' => $id, 'msg' => $msg]) . '#swpa-rep-items');
    exit;
}

function swpa_admin_event_purge(): void {
    swpa_admin_event_guard('swpa_event_purge');
    $id = (int) ($_POST['event_id'] ?? 0);
    $cfg = swpa_event_cfg($id);
    if (!$cfg) {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'notfound']));
        exit;
    }
    $end = swpa_event_end_ts($cfg);
    if (!$end || time() < $end) {
        wp_safe_redirect(swpa_admin_events_url(['edit' => $id, 'msg' => 'nopurge']));
        exit;
    }
    $n = swpa_event_purge($id);
    wp_safe_redirect(swpa_admin_events_url(['edit' => $id, 'msg' => 'purged', 'anon' => $n['anon'], 'del' => $n['deleted']]) . '#swpa-purge');
    exit;
}

/** Reminder on the plugin pages when registration data must be deleted. */
function swpa_admin_purge_notice(): void {
    if (!current_user_can(SWPA_CAP) || !str_starts_with(sanitize_key($_GET['page'] ?? ''), 'swpa')) {
        return;
    }
    foreach (swpa_events_purge_due() as $e) {
        echo '<div class="notice notice-warning"><p><strong>Datenschutz:</strong> Die Speicherfrist für die Anmeldedaten von „'
            . esc_html($e['title_de']) . '“ ist abgelaufen. <a href="' . esc_url(swpa_admin_events_url(['edit' => $e['id']]) . '#swpa-purge')
            . '">Jetzt löschen</a></p></div>';
    }
}

function swpa_admin_event_save(): void {
    swpa_admin_event_guard('swpa_event_save');
    $id = (int) ($_POST['event_id'] ?? 0);
    $old = swpa_event_cfg($id);
    if (!$old) {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'notfound']));
        exit;
    }
    $cfg = swpa_event_sanitize((array) ($_POST['cfg'] ?? []), $old);
    $msg = 'saved';
    if ($cfg['slug'] === '') {
        $cfg['slug'] = $old['slug'] ?? '';
        $msg = 'noslug';
    } elseif (!swpa_event_slug_free($cfg['slug'], $id)) {
        $cfg['slug'] = $old['slug'] ?? '';
        $msg = 'slug';
    }
    swpa_event_store($id, $cfg);
    wp_safe_redirect(swpa_admin_events_url(['edit' => $id, 'msg' => $msg]));
    exit;
}

/* ---------------------------------------------------------------- pages */

function swpa_admin_events_page(): void {
    if (!current_user_can(SWPA_CAP)) {
        wp_die('Keine Berechtigung.', 403);
    }
    wp_enqueue_style('swpa-admin-event', SWPA_URL . 'assets/admin_event.css', [], SWPA_VERSION);
    wp_enqueue_script('swpa-admin-event', SWPA_URL . 'assets/admin_event.js', [], SWPA_VERSION, true);
    if (!empty($_GET['edit'])) {
        wp_enqueue_media();
    }
    echo '<div class="wrap swpa-ev">';
    $msg = sanitize_key($_GET['msg'] ?? '');
    if (isset(SWPA_EVENT_MSGS[$msg])) {
        [$type, $text] = SWPA_EVENT_MSGS[$msg];
        if ($msg === 'purged') {
            $text .= sprintf(' %d Anmeldungen mit Rechnung auf die Rechnungsangaben reduziert, %d ohne Rechnung vollständig gelöscht.',
                (int) ($_GET['anon'] ?? 0), (int) ($_GET['del'] ?? 0));
        }
        echo '<div class="notice notice-' . $type . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
    }
    $edit = (int) ($_GET['edit'] ?? 0);
    $cfg = $edit ? swpa_event_cfg($edit) : null;
    if ($cfg) {
        swpa_admin_event_form($cfg);
    } else {
        swpa_admin_event_list();
    }
    echo '</div>';
}

function swpa_admin_event_list(): void {
    $act = fn($a, $args = []) => wp_nonce_url(add_query_arg(['action' => $a] + $args, admin_url('admin-post.php')), $a);
    echo '<h1 class="wp-heading-inline">Events</h1> <a class="page-title-action" href="' . esc_url($act('swpa_event_new')) . '">Neues Event</a>';
    if (!swpa_event_by_slug('tds-2027')) {
        echo ' <a class="page-title-action" href="' . esc_url($act('swpa_event_seed')) . '">TdS 2027 anlegen</a>';
    }
    echo '<hr class="wp-header-end">';
    $events = swpa_event_list();
    if (!$events) {
        echo '<p>Noch keine Events. Lege eins an – die Vorlage enthält schon Tage, Turniere, Buffet, Leihwaffe, Fragen und Zustimmungen wie beim TdS.</p>';
        return;
    }
    $states = ['open' => ['Anmeldung offen', 'open'], 'before' => ['wartet auf Start', 'before'],
               'after' => ['geschlossen', 'after'], 'inactive' => ['inaktiv', 'inactive']];
    echo '<table class="widefat striped swpa-ev-list"><thead><tr><th>Event</th><th>Shortcode / Anmeldeseiten</th><th>Anmeldezeitraum</th><th>Status</th><th>Anmeldungen</th><th></th></tr></thead><tbody>';
    foreach ($events as $e) {
        [$label, $cls] = $states[swpa_event_state($e)];
        $n = 0;
        foreach (swpa_reg_ids($e['id']) as $rid) {
            $n += get_post_meta($rid, '_swpa_status', true) === 'cancelled' ? 0 : 1;
        }
        $fmt = fn($s) => $s ? wp_date('d.m.Y H:i', swpa_local_ts($s)) : '–';
        $slug = $e['slug'] !== '' ? $e['slug'] : '(kein Kurzname)';
        echo '<tr><td><strong><a href="' . esc_url(swpa_admin_events_url(['edit' => $e['id']])) . '">' . esc_html($e['title_de']) . '</a></strong><br><code>' . esc_html($slug) . '</code></td>'
            . '<td><input type="text" readonly class="swpa-copy" value="' . esc_attr('[swp_anmeldung event="' . $e['slug'] . '" lang="de"]') . '">'
            . '<input type="text" readonly class="swpa-copy" value="' . esc_attr('[swp_anmeldung event="' . $e['slug'] . '" lang="en"]') . '">'
            . swpa_admin_event_pages_cell($e, $act) . '</td>'
            . '<td>' . esc_html($fmt($e['open']) . ' – ' . $fmt($e['close'])) . '</td>'
            . '<td><span class="swpa-state swpa-state-' . $cls . '">' . esc_html($label) . '</span>'
            . (!empty($e['force_open']) && !empty($e['active']) && empty($e['test']) ? ' <small>(Zeitraum überbrückt)</small>' : '')
            . (!empty($e['test']) && !empty($e['active']) ? ' <strong class="swpa-test-tag">TESTMODUS</strong>' : '') . '<br>' . swpa_admin_event_mode_links($e, $act) . '</td>'
            . '<td><a href="' . esc_url(admin_url('admin.php?page=swpa&event=' . $e['id'])) . '">' . $n . '</a>' . swpa_admin_event_tests_cell($e, $act) . '</td>'
            . '<td><a class="button" href="' . esc_url(swpa_admin_events_url(['edit' => $e['id']])) . '">Bearbeiten</a> '
            . '<a class="button" href="' . esc_url($act('swpa_event_dup', ['id' => $e['id']])) . '">Duplizieren</a> '
            . '<a class="button" target="_blank" href="' . esc_url(swpa_preview_url($e['slug'], 'de')) . '">Vorschau DE</a> '
            . '<a class="button" target="_blank" href="' . esc_url(swpa_preview_url($e['slug'], 'en')) . '">Vorschau EN</a> '
            . swpa_admin_event_delete_button($e) . '</td></tr>';
    }
    echo '</tbody></table><p class="description">„Anmeldeseiten DE + EN anlegen“ erzeugt zwei veröffentlichte Seiten mit dem Formular (gegenseitig verlinkt); den Anmeldebutton der Event-Seite auf diese Seiten verlinken. Vor dem Anmeldestart zeigen sie „Die Anmeldung öffnet am …“, bei Status „Aus“ nichts. Alternativ den Shortcode selbst in eine Seite einfügen (Block „Shortcode“); Klick in das Feld markiert den Text zum Kopieren.</p>';
}

/** Mode links for the event list: off / by registration period / open now. */
function swpa_admin_event_mode_links(array $e, callable $act): string {
    $cur = empty($e['active']) ? 'off' : (!empty($e['test']) ? 'test' : (!empty($e['force_open']) ? 'open' : 'period'));
    $out = [];
    foreach (['off' => 'Aus', 'test' => 'Test', 'period' => 'nach Zeitraum', 'open' => 'jetzt offen'] as $m => $l) {
        $out[] = $m === $cur ? '<strong class="swpa-mode-cur">' . esc_html($l) . '</strong>'
            : '<a class="swpa-mode" data-mode="' . $m . '" href="' . esc_url($act('swpa_event_mode', ['id' => $e['id'], 'mode' => $m])) . '">' . esc_html($l) . '</a>';
    }
    return '<span class="swpa-modes">' . implode(' | ', $out) . '</span>';
}

/** Delete button (form) for an event; only inactive events. The slug has to be typed to confirm. */
function swpa_admin_event_delete_button(array $e): string {
    if (!empty($e['active'])) {
        return '';
    }
    $ids = swpa_reg_ids($e['id']);
    $inv = 0;
    foreach ($ids as $rid) {
        $inv += get_post_meta($rid, '_swpa_invoice', true) ? 1 : 0;
    }
    return '<form method="post" class="swpa-evdelete-form" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . wp_nonce_field('swpa_event_delete', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="swpa_event_delete"><input type="hidden" name="event_id" value="' . (int) $e['id'] . '">'
        . '<input type="hidden" name="confirm" value="">'
        . '<button type="submit" class="button button-link-delete swpa-evdelete-btn" data-regs="' . count($ids) . '" data-inv="' . $inv . '" data-title="'
        . esc_attr($e['title_de']) . '" data-slug="' . esc_attr(swpa_event_confirm_word($e)) . '">Löschen</button></form>';
}

/** Word that has to be typed to delete an event: its slug, or "loeschen" without slug. */
function swpa_event_confirm_word(array $e): string {
    return $e['slug'] !== '' ? $e['slug'] : 'loeschen';
}

/** Registration pages (WP pages with the shortcode) created for an event, by language: ['de' => WP_Post, 'en' => WP_Post]. */
function swpa_event_form_pages(int $event_id): array {
    $pages = [];
    foreach (get_posts(['post_type' => 'page', 'post_status' => ['publish', 'draft', 'pending', 'private', 'future'], 'numberposts' => 10,
                        'meta_key' => '_swpa_form_event', 'meta_value' => (string) $event_id]) as $p) {
        $l = get_post_meta($p->ID, '_swpa_form_lang', true);
        if (in_array($l, ['de', 'en'], true) && !isset($pages[$l])) {
            $pages[$l] = $p;
        }
    }
    return $pages;
}

/** Block content of a registration page: link to the other language, then the form. */
function swpa_form_page_content(string $slug, string $lang, string $other_url): string {
    $link = $lang === 'de' ? 'English version' : 'Deutsche Version';
    return '<!-- wp:paragraph -->' . "\n" . '<p><a href="' . esc_url($other_url) . '" hreflang="' . ($lang === 'de' ? 'en' : 'de') . '">' . $link . '</a></p>' . "\n" . '<!-- /wp:paragraph -->'
        . "\n\n" . '<!-- wp:shortcode -->' . "\n" . '[swp_anmeldung event="' . $slug . '" lang="' . $lang . '"]' . "\n" . '<!-- /wp:shortcode -->';
}

/** Create the missing registration pages (DE, EN) of an event, published, each linking to the other. */
function swpa_event_create_form_pages(array $cfg): array {
    $pages = swpa_event_form_pages($cfg['id']);
    $names = ['de' => 'anmeldung-' . $cfg['slug'], 'en' => 'registration-' . $cfg['slug']];
    $titles = ['de' => 'Anmeldung ' . $cfg['title_de'], 'en' => 'Registration ' . ($cfg['title_en'] !== '' ? $cfg['title_en'] : $cfg['title_de'])];
    $created = 0;
    foreach (['de', 'en'] as $l) {
        if (isset($pages[$l])) {
            continue;
        }
        $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $titles[$l], 'post_name' => $names[$l],
                              'post_content' => swpa_form_page_content($cfg['slug'], $l, home_url('/')), 'comment_status' => 'closed', 'ping_status' => 'closed']);
        if ($id && !is_wp_error($id)) {
            update_post_meta($id, '_swpa_form_event', (string) $cfg['id']);
            update_post_meta($id, '_swpa_form_lang', $l);
            $pages[$l] = get_post($id);
            $created++;
        }
    }
    // cross links need both permalinks; only touch pages created now
    if ($created && isset($pages['de'], $pages['en'])) {
        foreach (['de' => 'en', 'en' => 'de'] as $l => $o) {
            if (str_contains($pages[$l]->post_content, 'href="' . esc_url(home_url('/')) . '"')) {
                wp_update_post(['ID' => $pages[$l]->ID, 'post_content' => swpa_form_page_content($cfg['slug'], $l, get_permalink($pages[$o]))]);
            }
        }
    }
    return ['created' => $created, 'pages' => swpa_event_form_pages($cfg['id'])];
}

function swpa_admin_event_pages(): void {
    swpa_admin_event_guard('swpa_event_pages');
    $cfg = swpa_event_cfg((int) ($_GET['id'] ?? 0));
    if (!$cfg) {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'notfound']));
        exit;
    }
    if ($cfg['slug'] === '') {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'noslugp']));
        exit;
    }
    $res = swpa_event_create_form_pages($cfg);
    wp_safe_redirect(swpa_admin_events_url(['msg' => $res['created'] ? 'pages' : 'pagesok']));
    exit;
}

/** IDs of the test registrations of an event. */
function swpa_event_test_ids(int $event_id): array {
    return array_values(array_filter(swpa_reg_ids($event_id), fn($id) => (bool) get_post_meta($id, '_swpa_test', true)));
}

/** Delete all test registrations of an event (they also hold places and code uses). Returns the number deleted. */
function swpa_event_delete_tests(int $event_id): int {
    $n = 0;
    foreach (swpa_event_test_ids($event_id) as $id) {
        $n += wp_delete_post($id, true) ? 1 : 0;
    }
    return $n;
}

/** Event list: number of test registrations and a delete button. */
function swpa_admin_event_tests_cell(array $e, callable $act): string {
    $n = count(swpa_event_test_ids($e['id']));
    if (!$n) {
        return '';
    }
    return '<br><small>davon ' . $n . ' Test</small><br><a class="button button-small swpa-deltests" data-n="' . $n . '" href="'
        . esc_url($act('swpa_event_deltests', ['id' => $e['id']])) . '">Testanmeldungen löschen</a>';
}

function swpa_admin_event_deltests(): void {
    swpa_admin_event_guard('swpa_event_deltests');
    $id = (int) ($_GET['id'] ?? 0);
    if (!swpa_event_cfg($id)) {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'notfound']));
        exit;
    }
    swpa_event_delete_tests($id);
    wp_safe_redirect(swpa_admin_events_url(['msg' => 'deltests']));
    exit;
}

/** Event list cell: links to the registration pages, or a button to create them. */
function swpa_admin_event_pages_cell(array $e, callable $act): string {
    $pages = swpa_event_form_pages($e['id']);
    $out = '';
    foreach (['de' => 'DE', 'en' => 'EN'] as $l => $label) {
        if (isset($pages[$l])) {
            $p = $pages[$l];
            $out .= '<div class="swpa-formpage">Seite ' . $label . ': <a target="_blank" href="' . esc_url(get_permalink($p)) . '">' . esc_html(get_permalink($p)) . '</a>'
                . ($p->post_status !== 'publish' ? ' <small>(' . esc_html(get_post_status_object($p->post_status)->label ?? $p->post_status) . ')</small>' : '')
                . ' · <a href="' . esc_url((string) get_edit_post_link($p->ID, 'url')) . '">bearbeiten</a></div>';
        }
    }
    if (count($pages) < 2 && $e['slug'] !== '') {
        $out .= '<a class="button swpa-pages-btn" href="' . esc_url($act('swpa_event_pages', ['id' => $e['id']])) . '">'
            . ($pages ? 'Fehlende Anmeldeseite anlegen' : 'Anmeldeseiten DE + EN anlegen') . '</a>';
    }
    return $out;
}

function swpa_admin_event_mode(): void {
    swpa_admin_event_guard('swpa_event_mode');
    $id = (int) ($_GET['id'] ?? 0);
    $cfg = swpa_event_cfg($id);
    if (!$cfg) {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'notfound']));
        exit;
    }
    $mode = sanitize_key((string) ($_GET['mode'] ?? ''));
    $cfg['active'] = in_array($mode, ['period', 'open', 'test'], true);
    $cfg['force_open'] = $mode === 'open';
    $cfg['test'] = $mode === 'test';
    swpa_event_store($id, $cfg);
    wp_safe_redirect(swpa_admin_events_url(['msg' => 'mode']));
    exit;
}

/** Repeatable table: $cols = [[label, renderer(row, name-prefix)]], rows + a <template> with __i__ as index. */
function swpa_admin_repeater(string $id, string $title, array $cols, array $rows, array $blank, string $help = '', ?callable $count = null): void {
    echo '<h2>' . esc_html($title) . '</h2>';
    if ($help !== '') {
        echo '<p class="description">' . wp_kses_post($help) . '</p>';
    }
    echo '<table class="widefat swpa-rep" id="swpa-rep-' . esc_attr($id) . '"><thead><tr>';
    foreach ($cols as [$label]) {
        echo '<th>' . esc_html($label) . '</th>';
    }
    echo '<th class="swpa-rep-act"></th></tr></thead><tbody>';
    $render = function (array $row, string $i) use ($cols, $id, $count) {
        $n = $count ? (int) $count($row) : 0;
        $h = '<tr data-count="' . $n . '">';
        foreach ($cols as [, $fn]) {
            $h .= '<td>' . $fn($row, "cfg[$id][$i]") . '</td>';
        }
        $h .= '<td class="swpa-rep-act">' . ($n ? '<span class="swpa-used" title="So oft schon gebucht/gewählt">' . $n . '×</span>' : '')
            . '<button type="button" class="button-link swpa-up" title="nach oben">▲</button>'
            . '<button type="button" class="button-link swpa-down" title="nach unten">▼</button>'
            . '<button type="button" class="button-link swpa-del" title="Zeile entfernen">✕</button></td></tr>';
        return $h;
    };
    foreach (array_values($rows) as $i => $row) {
        echo $render($row, (string) $i);
    }
    echo '</tbody></table><template id="swpa-tpl-' . esc_attr($id) . '">' . $render($blank, '__i__') . '</template>'
        . '<p><button type="button" class="button swpa-add" data-rep="' . esc_attr($id) . '">+ Zeile hinzufügen</button></p>';
}

function swpa_admin_event_form(array $cfg): void {
    $id = $cfg['id'];
    $usage = swpa_admin_event_usage($id);
    $v = fn($k) => esc_attr((string) ($cfg[$k] ?? ''));
    $in = fn($name, $val, $extra = '') => '<input type="text" name="' . esc_attr($name) . '" value="' . esc_attr((string) $val) . '" ' . $extra . '>';
    $hid = fn($row, $p) => '<input type="hidden" name="' . $p . '[key]" value="' . esc_attr($row['key'] ?? '') . '">';
    $chk = fn($name, $on) => '<input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked(!empty($on), true, false) . '>';

    echo '<h1>Event bearbeiten: ' . esc_html($cfg['title_de']) . '</h1>';
    echo '<p><a href="' . esc_url(swpa_admin_events_url()) . '">← alle Events</a>';
    if ($usage['total']) {
        echo ' · <strong>' . (int) $usage['total'] . ' aktive Anmeldungen</strong> – beim Löschen von Positionen oder Antworten bitte vorsichtig sein (Zahlen in den Tabellen = so oft schon gebucht).';
    }
    echo '</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-ev-form" data-used="' . (int) $usage['total'] . '">';
    wp_nonce_field('swpa_event_save');
    echo '<input type="hidden" name="action" value="swpa_event_save"><input type="hidden" name="event_id" value="' . (int) $id . '">';

    // general
    echo '<h2>Allgemein</h2><table class="form-table"><tbody>'
        . '<tr><th>Kurzname (für den Shortcode)</th><td><input type="text" name="cfg[slug]" value="' . $v('slug') . '" pattern="[a-z0-9-]+" required>'
        . '<p class="description">Nur Kleinbuchstaben, Ziffern und Bindestriche, z.B. <code>tds-2027</code>. Shortcode: <code>[swp_anmeldung event="' . esc_html($cfg['slug']) . '" lang="de"]</code> bzw. <code>lang="en"</code>.</p></td></tr>'
        . '<tr><th>Kürzel für Rechnungsnummern</th><td><input type="text" name="cfg[abbr]" value="' . $v('abbr') . '" maxlength="10" pattern="[A-Za-z0-9]*" class="small-text" style="width:8em" placeholder="TDS">'
        . '<p class="description">Großbuchstaben/Ziffern, z.B. <code>TDS</code> oder <code>SOTR</code>. Nächste Rechnungsnummer: <code>' . esc_html(swpa_invoice_number_example($cfg)) . '</code> '
        . '(Jahr = Jahr des letzten Eventtags; fortlaufend je Kürzel und Jahr). Leer = <code>' . esc_html(swpa_invoice_number_example(null)) . '</code>. '
        . 'Nach den ersten Rechnungen nicht mehr ändern.</p></td></tr>'
        . '<tr><th>Titel Deutsch / Englisch</th><td>' . $in('cfg[title_de]', $cfg['title_de'], 'class="regular-text" required') . ' ' . $in('cfg[title_en]', $cfg['title_en'], 'class="regular-text"') . '</td></tr>'
        . '<tr><th>Anmeldung aktiv</th><td><label>' . $chk('cfg[active]', $cfg['active']) . ' Formular ist (im Anmeldezeitraum) für alle sichtbar</label>'
        . '<p class="description">Inaktiv sehen nur Admins das Formular (Vorschau, Testanmeldungen möglich).</p>'
        . '<label>' . $chk('cfg[force_open]', $cfg['force_open'] ?? false) . ' Anmeldezeitraum ignorieren – Anmeldung sofort offen (solange aktiv)</label><br>'
        . '<label>' . $chk('cfg[test]', $cfg['test'] ?? false) . ' Testmodus – nur eingeloggte Admins sehen das Formular und können es absenden; ihre Anmeldungen sind als Test markiert (Rechnungsnummern TEST-…, „TESTLAUF“ auf Rechnung und in Mails). Besucher*innen sehen den normalen Stand (z.B. „Die Anmeldung öffnet am …“).</label></td></tr>'
        . '<tr><th>Anmeldezeitraum</th><td>von <input type="datetime-local" name="cfg[open]" value="' . $v('open') . '"> bis <input type="datetime-local" name="cfg[close]" value="' . $v('close') . '">'
        . '<p class="description">Zeitzone der Website (' . esc_html(wp_timezone_string()) . '). Leer = ohne Grenze.</p></td></tr>'
        . '<tr><th>Letzter Eventtag</th><td><input type="date" name="cfg[end]" value="' . $v('end') . '">'
        . '<p class="description">Ab diesem Tag läuft die Speicherfrist der Anmeldedaten (' . SWPA_RETENTION_MONTHS . ' Monate). Leer = Anmeldeschluss zählt.</p></td></tr>'
        . '<tr><th>Ticketpreise nach Tagen</th><td><input type="text" name="cfg[day_prices]" value="' . esc_attr(implode('; ', array_map(fn($p) => rtrim(rtrim(number_format((float) $p, 2, ',', ''), '0'), ','), $cfg['day_prices'] ?? []))) . '" placeholder="40; 60">'
        . '<p class="description">Preis für 1 Tag; 2 Tage; … mit Turnier- und/oder Workshopteilnahme, getrennt durch Semikolon (z.B. <code>40; 60</code>). Leer = es zählen nur die Preise der einzelnen Positionen. Buffet und Leihwaffen kommen immer extra dazu.</p></td></tr>'
        . '<tr><th>Nur Workshop (ohne Turnier)</th><td><input type="number" min="0" max="100" name="cfg[workshop_pct]" value="' . esc_attr((string) swpa_workshop_pct($cfg)) . '" class="small-text"> % des Ticketpreises'
        . '<p class="description">Gilt, wenn jemand Workshops bucht, aber kein Turnier – nur wenn unten kein Festpreis steht. 100 = kein Nachlass.</p></td></tr>'
        . '<tr><th>Workshop-Preise</th><td><label>Nur Workshop (ohne Turnier), Festpreis <input type="text" name="cfg[workshop_price]" value="' . esc_attr(swpa_workshop_price($cfg) === null ? '' : rtrim(rtrim(number_format(swpa_workshop_price($cfg), 2, ',', ''), '0'), ',')) . '" class="small-text" placeholder="30"> €</label><br>'
        . '<label>Turnier an einem Tag + Workshop an einem Tag ohne Turnier, Ticketpreis <input type="text" name="cfg[workshop_combo]" value="' . esc_attr(swpa_workshop_combo($cfg) === null ? '' : rtrim(rtrim(number_format(swpa_workshop_combo($cfg), 2, ',', ''), '0'), ',')) . '" class="small-text" placeholder="50"> €</label>'
        . '<p class="description">Leer = nicht benutzt (dann gilt der Prozentsatz bzw. der normale Tagespreis). Workshop am selben Tag wie das Turnier kostet nichts extra (im Tagesticket).</p></td></tr>'
        . '<tr><th>Ranglistenpauschale</th><td><input type="text" name="cfg[rank_fee]" value="' . esc_attr(rtrim(rtrim(number_format((float) ($cfg['rank_fee'] ?? 0), 2, ',', ''), '0'), ',')) . '" class="small-text" placeholder="0"> €  '
        . '<select name="cfg[rank_mode]"><option value="each"' . selected($cfg['rank_mode'] ?? 'each', 'each', false) . '>je DDHF-Turnier</option><option value="once"' . selected($cfg['rank_mode'] ?? 'each', 'once', false) . '>einmal je Anmeldung</option></select>'
        . '<p class="description">Wird auf den Preis aufgeschlagen für Turniere mit Häkchen „DDHF/HR“ (nie rabattiert; Rabattcodes können sie unten bei den Codes mit „erlässt Rangl.-Pauschale“ erlassen). 0 = aus. Erscheint als eigene Zeile in Formular-Summe, Bestätigung und Rechnung.</p>'
        . '<div class="swpa-two"><label>Bezeichnung Deutsch<input type="text" name="cfg[rank_de]" value="' . esc_attr($cfg['rank_de'] ?? '') . '"></label><label>Englisch<input type="text" name="cfg[rank_en]" value="' . esc_attr($cfg['rank_en'] ?? '') . '"></label></div>'
        . '<div class="swpa-two"><label>Hinweistext im Formular Deutsch<textarea name="cfg[rank_help_de]" rows="3">' . esc_textarea($cfg['rank_help_de'] ?? '') . '</textarea></label>'
        . '<label>Englisch<textarea name="cfg[rank_help_en]" rows="3">' . esc_textarea($cfg['rank_help_en'] ?? '') . '</textarea></label></div></td></tr>'
        . '<tr><th>HEMA-Ratings-ID</th><td><label>' . $chk('cfg[hr_ask]', (bool) ($cfg['hr_ask'] ?? true)) . ' im Formular abfragen (Pflichtfeld)</label><p class="description">Wird nur gefragt, wenn mindestens ein Turnier „DDHF/HR“ angehakt hat – unabhängig davon, ob das Event etwas kostet.</p></td></tr>'
        . '<tr><th>Geschenktickets</th><td><label>' . $chk('cfg[gift]', !empty($cfg['gift'])) . ' Geschenktickets anbieten</label>'
        . '<p class="description">Im Formular erscheint das Häkchen „Das ist ein Geschenk“. Die schenkende Person bekommt Rechnung und eine Ticketbestätigung ohne Preis (zwei PDFs) und gibt diese selbst weiter.</p>'
        . '<div class="swpa-two"><label>Hinweistext auf der Bestätigung (Deutsch)<textarea name="cfg[gift_hint_de]" rows="9">' . esc_textarea(swpa_gift_hint_template($cfg, 'de')) . '</textarea></label>'
        . '<label>Englisch<textarea name="cfg[gift_hint_en]" rows="9">' . esc_textarea(swpa_gift_hint_template($cfg, 'en')) . '</textarea></label></div>'
        . '<p class="description"><code>{name}</code> = Eintrag „Geschenk von“ (leer: „Die schenkende Person“), <code>{weitergaben}</code> = Satz zur Weitergabe der Ergebnisse, passend zu den gebuchten Turnieren (ohne solche Turniere leer). Feld leeren = Standardtext.</p></td></tr>'
        . '<tr><th>Notfallkontakt</th><td><label>' . $chk('cfg[emergency]', swpa_event_emergency($cfg)) . ' Name und Telefonnummer abfragen</label> &nbsp; <label>' . $chk('cfg[emergency_optional]', swpa_emergency_optional($cfg)) . ' freiwillig (darf leer bleiben)</label>'
        . '<p class="description">Wird abgefragt, sobald ein Turnier oder Workshop gewählt ist (Pflicht, wenn „freiwillig“ aus ist; sonst müssen bei einer Eingabe Name und Telefon beide stimmen); Besucher*innen werden nicht gefragt. Steht im Ticket und im CSV-Export, nicht in den E-Mails.</p></td></tr>'
        . '<tr><th>Zahlungsarten</th><td>';
    foreach (SWPA_PAYMENTS as $k => [$de]) {
        echo '<label style="margin-right:1.5em"><input type="checkbox" name="cfg[payments][]" value="' . esc_attr($k) . '"' . checked(in_array($k, $cfg['payments'], true), true, false) . '> ' . esc_html($de) . '</label>';
    }
    echo '<p style="margin-top:.8em"><strong>Höchstzahl Tickets je Ticketart</strong> (0 = unbegrenzt; stornierte zählen nicht; ist die Zahl erreicht, kommt im Formular die Warteliste):<br>';
    foreach (SWPA_TYPES as $k => $l) {
        echo '<label style="display:inline-block;margin:.3em 1.2em .3em 0">' . esc_html($l) . ' <input type="number" min="0" style="width:5em" name="cfg[type_caps][' . esc_attr($k) . ']" value="' . (int) swpa_type_cap($cfg, $k) . '"></label>';
    }
    echo '<br><span class="description">Die Ticketart ergibt sich aus dem Rabattcode (Normalfall: Teilnehmer*in). Plätze je Turnier/Workshop stellst du bei den Positionen ein.</span></p>';
    $rule = swpa_cash_rule($cfg);
    echo '<p style="margin-top:.6em"><label>Barzahlung: <select name="cfg[cash_rule]">'
        . '<option value="free"' . selected($rule, 'free', false) . '>immer möglich</option>'
        . '<option value="noshirt"' . selected($rule, 'noshirt', false) . '>nicht mit Shirt-Bestellung (Ausnahme: Barzahl-Code)</option>'
        . '<option value="code"' . selected($rule, 'code', false) . '>nur mit Barzahl-Code</option></select></label></p>'
        . '<p><label>Barzahl-Codes (einer pro Zeile oder mit Komma getrennt)<br><textarea name="cfg[cash_codes]" rows="2" class="large-text" placeholder="BAR-ANNA">'
        . esc_textarea(implode("\n", (array) ($cfg['cash_codes'] ?? []))) . '</textarea></label></p>'
        . '<p class="description">Wer bar zahlen will, muss uns vorher kontaktieren und bekommt einen Code; mit gültigem Code geht Barzahlung auch mit Shirt. '
        . 'Im Formular erscheint das Code-Feld nur, wenn die Regel greift. Im Backend (Ticket bearbeiten) gilt die Regel nicht.</p>'
        . '</td></tr>'
        . '<tr><th>Zahlungsfrist (Tage)</th><td><input type="number" min="0" max="90" name="cfg[pay_days]" value="' . (int) $cfg['pay_days'] . '" class="small-text"></td></tr>'
        . '<tr><th>Link Datenschutzerklärung</th><td><input type="url" name="cfg[privacy_url]" value="' . esc_attr($cfg['privacy_url']) . '" class="large-text"></td></tr>'
        . '<tr><th>Infotext über dem Formular</th><td><div class="swpa-two"><label>Deutsch<textarea name="cfg[info_de]" rows="4">' . esc_textarea($cfg['info_de']) . '</textarea></label>'
        . '<label>Englisch<textarea name="cfg[info_en]" rows="4">' . esc_textarea($cfg['info_en']) . '</textarea></label></div></td></tr>'
        . '</tbody></table>';

    // days
    swpa_admin_repeater('days', 'Tage', [
        ['Deutsch', fn($r, $p) => $hid($r, $p) . $in("{$p}[de]", $r['de'] ?? '', 'placeholder="z.B. Samstag, 6. Februar"')],
        ['Englisch', fn($r, $p) => $in("{$p}[en]", $r['en'] ?? '', 'placeholder="e.g. Saturday, 6 February"')],
    ], $cfg['days'], ['key' => '', 'de' => '', 'en' => ''],
        'Neue Tage sind bei den Positionen erst nach dem Speichern auswählbar.',
        function ($r) use ($cfg, $usage) {
            $n = 0;
            foreach ($cfg['items'] as $it) {
                $n += $it['day'] === ($r['key'] ?? '') ? ($usage['items'][$it['key']] ?? 0) : 0;
            }
            return $n;
        });

    // items
    $groupSel = function ($r, $p) {
        $h = '<select name="' . $p . '[group]">';
        foreach (SWPA_GROUPS as $k => [$de]) {
            $h .= '<option value="' . esc_attr($k) . '"' . selected($r['group'] ?? 'tournament', $k, false) . '>' . esc_html($de) . '</option>';
        }
        return $h . '</select>';
    };
    $daySel = function ($r, $p) use ($cfg) {
        $h = '<select name="' . $p . '[day]"><option value="">(kein Tag)</option>';
        foreach ($cfg['days'] as $d) {
            $h .= '<option value="' . esc_attr($d['key']) . '"' . selected($r['day'] ?? '', $d['key'], false) . '>' . esc_html($d['de']) . '</option>';
        }
        return $h . '</select>';
    };
    swpa_admin_repeater('items', 'Positionen (Turniere, Workshops, Buffet, Leihwaffen, Besucher*innen)', [
        ['Art', fn($r, $p) => $hid($r, $p) . $groupSel($r, $p)],
        ['Tag', $daySel],
        ['Deutsch', fn($r, $p) => $in("{$p}[de]", $r['de'] ?? '')],
        ['Englisch', fn($r, $p) => $in("{$p}[en]", $r['en'] ?? '')],
        ['Preis €', fn($r, $p) => '<input type="text" inputmode="decimal" class="swpa-num" name="' . $p . '[price]" value="' . esc_attr(str_replace('.', ',', (string) ($r['price'] ?? 0))) . '">'],
        ['Plätze', fn($r, $p) => '<input type="number" min="0" class="swpa-num" name="' . $p . '[cap]" value="' . (int) ($r['cap'] ?? 0) . '" title="0 = unbegrenzt">'],
        ['Damen+', fn($r, $p) => $chk("{$p}[women]", $r['women'] ?? false)],
        ['DDHF/HR', fn($r, $p) => '<span title="Turnier zählt für DDHF-Rangliste/HEMA Ratings (dann ist die Zustimmung „bei DDHF/HR-Turnier“ Pflicht)">' . $chk("{$p}[ddhf]", $r['ddhf'] ?? true) . '</span>'],
        ['TdS-Liga', fn($r, $p) => '<span title="Turnier zählt für die TdS-Liga (dann ist die Zustimmung „bei TdS-Liga-Turnier“ Pflicht)">' . $chk("{$p}[liga]", $r['liga'] ?? true) . '</span>'],
        ['Hinweis DE / EN (optional)', fn($r, $p) => $in("{$p}[help_de]", $r['help_de'] ?? '', 'placeholder="Deutsch"') . $in("{$p}[help_en]", $r['help_en'] ?? '', 'placeholder="Englisch"')
            . '<input type="url" name="' . $p . '[help_url_de]" value="' . esc_attr($r['help_url_de'] ?? ($r['help_url'] ?? '')) . '" placeholder="Link Event-Seite Deutsch (optional)" title="Zeigt hinter dem Hinweis einen Link „Details“">'
            . '<input type="url" name="' . $p . '[help_url_en]" value="' . esc_attr($r['help_url_en'] ?? '') . '" placeholder="Link Event-Seite Englisch (optional)" title="Leer = der deutsche Link wird auch im englischen Formular genutzt">'],
    ], $cfg['items'], ['key' => '', 'group' => 'tournament', 'day' => '', 'de' => '', 'en' => '', 'price' => 0, 'cap' => 0, 'women' => false, 'help_de' => '', 'help_en' => '', 'help_url_de' => '', 'help_url_en' => '', 'ddhf' => true, 'liga' => true],
        'Turniere und Workshops mit Preis 0 sind im Tagesticket enthalten. Plätze 0 = unbegrenzt. Leihwaffen gibt es nur zusammen mit einem Turnier am selben Tag (im Text sagen, für welches Turnier). Zeilen ohne deutschen Text werden beim Speichern entfernt.',
        fn($r) => $usage['items'][$r['key'] ?? ''] ?? 0);
    $regs = count(swpa_reg_ids($id));
    $tplItems = array_map(fn($i) => [$i['group'], $i['de']], swpa_event_template()['items']);
    $sameItems = array_map(fn($i) => [$i['group'], $i['de']], $cfg['items']) === $tplItems;
    echo '<p><button type="submit" form="swpa-items-tpl" class="button swpa-items-tpl"' . ($regs ? ' disabled' : '') . '>Positionen aus Vorlage übernehmen</button> '
        . '<span class="description">' . ($sameItems ? 'Entspricht der Vorlage.' : '<strong>Weicht von der aktuellen Vorlage ab.</strong>')
        . ($regs ? ' Nicht möglich, weil es schon Anmeldungen gibt.'
            : ' Ersetzt alle Positionen dieses Events durch die der Vorlage (Tage nach Reihenfolge); ungespeicherte Änderungen gehen verloren.') . '</span></p>';

    swpa_admin_event_shirt_section($cfg, $in, $hid, $chk);

    // discount codes
    $typeSel = function ($r, $p) {
        $h = '<select name="' . $p . '[type]">';
        foreach (SWPA_TYPES as $k => $l) {
            $h .= '<option value="' . esc_attr($k) . '"' . selected($r['type'] ?? 'participant', $k, false) . '>' . esc_html($l) . '</option>';
        }
        return $h . '</select>';
    };
    $num = fn($name, $val) => '<input type="text" inputmode="decimal" class="swpa-num" name="' . esc_attr($name) . '" value="' . esc_attr(str_replace('.', ',', (string) $val)) . '">';
    swpa_admin_repeater('codes', 'Rabattcodes (z.B. für die Orga)', [
        ['Code', fn($r, $p) => $hid($r, $p) . $in("{$p}[code]", $r['code'] ?? '', 'placeholder="ORGA27" style="text-transform:uppercase"')],
        ['Bezeichnung (Rechnung)', fn($r, $p) => $in("{$p}[label]", $r['label'] ?? '', 'placeholder="Orga"')],
        ['Rabatt %', fn($r, $p) => $num("{$p}[pct]", $r['pct'] ?? 0)],
        ['Rabatt €', fn($r, $p) => $num("{$p}[amount]", $r['amount'] ?? 0)],
        ['Festpreis bei Turnier €', fn($r, $p) => '<input type="text" inputmode="decimal" class="swpa-num" name="' . $p . '[fixed]" value="' . esc_attr(str_replace('.', ',', (string) ($r['fixed'] ?? ''))) . '" placeholder="–" title="leer = kein Festpreis">'],
        ['Rabatt auch auf', function ($r, $p) {
            $on = swpa_code_extras($r);
            $h = '<span class="swpa-code-extras">';
            foreach (SWPA_CODE_EXTRAS as $k => $l) {
                $h .= '<label style="display:block;white-space:nowrap"><input type="checkbox" name="' . esc_attr($p) . '[extras][]" value="' . esc_attr($k) . '"'
                    . checked(in_array($k, $on, true), true, false) . '> ' . esc_html($l) . '</label>';
            }
            return $h . '</span>';
        }],
        ['erlässt Rangl.-Pauschale', fn($r, $p) => '<span title="Mit diesem Code entfällt die Ranglistenpauschale (z.B. Freitickets, Orga, Helfer*innen)">' . $chk("{$p}[rank_waive]", $r['rank_waive'] ?? false) . '</span>'],
        ['Ticketart', $typeSel],
        ['max. Nutzungen', fn($r, $p) => '<input type="number" min="0" class="swpa-num" name="' . $p . '[max]" value="' . (int) ($r['max'] ?? 0) . '" title="0 = unbegrenzt">'],
    ], $cfg['codes'] ?? [], ['key' => '', 'code' => '', 'label' => '', 'pct' => 0, 'amount' => 0, 'fixed' => '', 'extras' => [], 'rank_waive' => false, 'type' => 'participant', 'max' => 0],
        'Wer im Formular einen Code eingibt, bekommt den Rabatt aufs Ticket (Tagesticket, Turniere, Workshops); unter „Rabatt auch auf“ wählst du je Code, '
        . 'was zusätzlich rabattiert wird: Buffet/Essen, Leihwaffe, Sonstiges, Shirts (z.B. Orga: Ticket und Essen frei, Shirt bezahlt). '
        . 'Rabatt % und € lassen sich kombinieren; der Betrag wird nie negativ. 100 % = Ticket (und die angehakten Extras) kostenlos. '
        . '„Festpreis bei Turnier“: Das Ticket kostet mit Turnierteilnahme genau diesen Betrag (einmal, egal wie viele Tage), ohne Turnier nichts; '
        . 'Rabatt %/€ gelten dann nur für die angehakten Extras. Die Ticketart ordnet die Anmeldung zu (z.B. Orga). '
        . 'Ändern wirkt nur auf neue Anmeldungen; bestehende behalten den Rabatt, mit dem sie angemeldet wurden. '
        . 'Max. Nutzungen 0 = unbegrenzt; stornierte Anmeldungen zählen nicht. Codes werden ohne Leerzeichen in Großbuchstaben gespeichert. '
        . 'Das Formularfeld erscheint nur, wenn es mindestens einen Code gibt.',
        fn($r) => ($r['code'] ?? '') !== '' ? swpa_code_uses($id, $r['code']) : 0);

    // DDHF
    echo '<h2>DDHF-Ranglisten-Kategorie</h2><table class="form-table"><tbody>'
        . '<tr><th>Bezeichnung DE / EN</th><td>' . $in('cfg[ddhf_label_de]', $cfg['ddhf_label_de'] ?? '', 'class="regular-text"') . ' ' . $in('cfg[ddhf_label_en]', $cfg['ddhf_label_en'] ?? '', 'class="regular-text"') . '</td></tr>'
        . '<tr><th>Erklärung</th><td><div class="swpa-two"><label>Deutsch<textarea name="cfg[ddhf_help_de]" rows="3">' . esc_textarea($cfg['ddhf_help_de'] ?? '') . '</textarea></label>'
        . '<label>Englisch<textarea name="cfg[ddhf_help_en]" rows="3">' . esc_textarea($cfg['ddhf_help_en'] ?? '') . '</textarea></label></div></td></tr></tbody></table>';
    swpa_admin_repeater('ddhf', 'Auswahlmöglichkeiten', [
        ['Deutsch', fn($r, $p) => $hid($r, $p) . $in("{$p}[de]", $r['de'] ?? '', 'class="large-text"')],
        ['Englisch', fn($r, $p) => $in("{$p}[en]", $r['en'] ?? '', 'class="large-text"')],
    ], $cfg['ddhf'], ['key' => '', 'de' => '', 'en' => ''], 'Keine Zeile = das Feld erscheint nicht im Formular.',
        fn($r) => $usage['ddhf'][$r['key'] ?? ''] ?? 0);

    // questions
    $optText = fn($q) => implode("\n", array_map(fn($o) => $o['de'] . ($o['en'] !== '' ? ' | ' . $o['en'] : ''), $q['options'] ?? []));
    $optUse = function ($q) use ($usage) {
        $parts = [];
        foreach ($q['options'] ?? [] as $o) {
            $n = $usage['options'][$q['key'] ?? ''][$o['key']] ?? 0;
            if ($n) {
                $parts[] = esc_html($o['de']) . ': ' . $n;
            }
        }
        return $parts ? '<small class="swpa-optuse">Bisher: ' . implode(', ', $parts) . '</small>' : '';
    };
    swpa_admin_repeater('questions', 'Weitere Fragen (Auswahl, z.B. Gemeinschaftsabend, Kampfrichten)', [
        ['Frage DE / EN', fn($r, $p) => $hid($r, $p) . $in("{$p}[de]", $r['de'] ?? '', 'class="large-text" placeholder="Deutsch"') . $in("{$p}[en]", $r['en'] ?? '', 'class="large-text" placeholder="Englisch"')],
        ['Hinweis DE / EN', fn($r, $p) => '<textarea name="' . $p . '[help_de]" rows="2" placeholder="Deutsch">' . esc_textarea($r['help_de'] ?? '') . '</textarea>'
            . '<textarea name="' . $p . '[help_en]" rows="2" placeholder="Englisch">' . esc_textarea($r['help_en'] ?? '') . '</textarea>'],
        ['Antworten (je Zeile: Deutsch | Englisch)', fn($r, $p) => '<textarea name="' . $p . '[options]" rows="4" class="swpa-opts" placeholder="Ja | Yes&#10;Nein | No">' . esc_textarea($optText($r)) . '</textarea>' . $optUse($r)],
        ['Pflicht', fn($r, $p) => $chk("{$p}[required]", $r['required'] ?? true)],
    ], $cfg['questions'] ?? [], ['key' => '', 'de' => '', 'en' => '', 'help_de' => '', 'help_en' => '', 'options' => [], 'required' => true],
        'Antworttexte darfst du ändern oder umsortieren – bereits gegebene Antworten bleiben zugeordnet. Eine gelöschte Antwortzeile fällt aus der Auswertung.',
        fn($r) => array_sum($usage['options'][$r['key'] ?? ''] ?? []));

    // consents
    swpa_admin_repeater('consents', 'Zustimmungen', [
        ['Art', fn($r, $p) => $hid($r, $p) . '<select name="' . $p . '[type]"><option value="check"' . selected($r['type'] ?? 'check', 'check', false) . '>Häkchen</option>'
            . '<option value="yesno"' . selected($r['type'] ?? 'check', 'yesno', false) . '>Ja/Nein wählen</option></select>'],
        ['Pflicht', fn($r, $p) => $chk("{$p}[required]", $r['required'] ?? false)],
        ['gilt', function ($r, $p) {
            $h = '<select name="' . $p . '[when]">';
            foreach (SWPA_CONSENT_WHEN as $k => $l) {
                $h .= '<option value="' . esc_attr($k) . '"' . selected($r['when'] ?? '', $k, false) . '>' . esc_html($l) . '</option>';
            }
            return $h . '</select>';
        }],
        ['Text DE / EN', fn($r, $p) => '<textarea name="' . $p . '[de]" rows="3" placeholder="Deutsch">' . esc_textarea($r['de'] ?? '') . '</textarea>'
            . '<textarea name="' . $p . '[en]" rows="3" placeholder="Englisch">' . esc_textarea($r['en'] ?? '') . '</textarea>'],
        ['Link zum Dokument DE / EN', fn($r, $p) => '<input type="url" name="' . $p . '[url]" value="' . esc_attr($r['url'] ?? '') . '" placeholder="Deutsch: https://…">'
            . '<input type="url" name="' . $p . '[url_en]" value="' . esc_attr($r['url_en'] ?? '') . '" placeholder="Englisch (leer = deutscher Link)">'],
    ], $cfg['consents'], ['key' => '', 'type' => 'check', 'required' => false, 'when' => '', 'de' => '', 'en' => '', 'url' => '', 'url_en' => ''],
        '„gilt“: Die Zustimmung erscheint (und ist ggf. Pflicht) nur, wenn ein passendes Turnier gewählt ist – „bei DDHF/HR-Turnier“ bzw. „bei TdS-Liga-Turnier“ richtet sich nach den Häkchen DDHF/HR und TdS-Liga bei den Positionen. '
        . '„Häkchen“ + Pflicht = muss angehakt werden; ohne Pflicht = freiwillig. „Ja/Nein wählen“ = man muss sich aktiv entscheiden (z.B. Fotos). Beim Datenschutz wird zusätzlich der Link zur Datenschutzerklärung angezeigt.');
    $tplKeys = array_column(swpa_event_template()['consents'], 'key');
    $same = array_column($cfg['consents'], 'key') === $tplKeys;
    echo '<p><button type="submit" form="swpa-consents-tpl" class="button swpa-consents-tpl" data-used="' . (int) $usage['total'] . '">Zustimmungen aus Vorlage übernehmen</button> '
        . '<span class="description">' . ($same ? 'Entspricht der Vorlage (Reihenfolge der Zustimmungen).'
            : '<strong>Weicht von der aktuellen Vorlage ab.</strong>') . ' Ersetzt alle Zustimmungen dieses Events durch die der Vorlage; ungespeicherte Änderungen oben gehen verloren.</span></p>';

    echo '<p class="submit"><button type="submit" class="button button-primary button-large">Event speichern</button></p></form>';
    echo '<form method="post" id="swpa-items-tpl" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('swpa_event_items');
    echo '<input type="hidden" name="action" value="swpa_event_items"><input type="hidden" name="event_id" value="' . (int) $id . '"></form>';
    echo '<form method="post" id="swpa-consents-tpl" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('swpa_event_consents');
    echo '<input type="hidden" name="action" value="swpa_event_consents"><input type="hidden" name="event_id" value="' . (int) $id . '"></form>';
    swpa_admin_event_purge_box($cfg);
    swpa_admin_event_delete_box($cfg);
}

/** Event editor: optional event shirt (price, cuts and sizes, order deadline, mockups, text preview). */
function swpa_admin_event_shirt_section(array $cfg, callable $in, callable $hid, callable $chk): void {
    $s = swpa_shirt_cfg($cfg);
    $n = fn($k) => esc_attr(str_replace('.', ',', (string) $s[$k]));
    $until = swpa_shirt_until_ts($cfg);
    $media = function (string $k, string $label) use ($s) {
        $url = $s[$k] ? wp_get_attachment_image_url((int) $s[$k], 'medium') : '';
        return '<div class="swpa-media"><input type="hidden" name="cfg[shirt][' . $k . ']" value="' . (int) $s[$k] . '">'
            . '<img src="' . esc_url($url) . '" alt="" style="max-height:140px;' . ($url ? '' : 'display:none') . '"><br>'
            . '<button type="button" class="button swpa-media-pick">' . esc_html($label) . ' wählen</button> <button type="button" class="button-link swpa-media-clear">entfernen</button></div>';
    };
    echo '<h2 id="swpa-shirt">Event-Shirt (optional)</h2><table class="form-table"><tbody>'
        . '<tr><th>Shirt anbieten</th><td><label>' . $chk('cfg[shirt][on]', $s['on']) . ' Im Formular Shirts zum Bestellen anbieten</label>'
        . '<p class="description">Mehrere Shirts pro Anmeldung möglich, jedes mit Schnitt, Größe und optionalem Text hinten. Shirts werden nur rabattiert, wenn ein Rabattcode „Rabatt auch auf: Shirts“ hat; sonst zahlen auch Freitickets (Orga, Helfer*innen) sie. '
        . 'Übersicht für die Sammelbestellung: Anmeldungen → Shirts.</p></td></tr>'
        . '<tr><th>Shirt-Art</th><td><select name="cfg[shirt][module]"><option value="tds"' . selected($s['module'], 'tds', false) . '>TdS-Eventshirt (Unisex Navy, Fechterpaar + Spruch + Name wählen)</option>'
        . '<option value="" ' . selected($s['module'], '', false) . '>Allgemein (Schnitt, Größe, freier Text hinten)</option></select>'
        . '<p class="description">Beim TdS-Eventshirt gelten: Unisex, Größen XS–2XL, Vorschau mit Mockup im Formular. Schnitte, Mockups, Textposition und Aufpreis unten werden dann nicht benutzt. Der Name steht im Spruch 3; Preis pro Shirt s.u.</p></td></tr>'
        . '<tr><th>Bezeichnung DE / EN</th><td>' . $in('cfg[shirt][de]', $s['de'], 'class="regular-text"') . ' ' . $in('cfg[shirt][en]', $s['en'], 'class="regular-text"') . '</td></tr>'
        . '<tr><th>Preis pro Shirt €</th><td><input type="text" inputmode="decimal" class="small-text" name="cfg[shirt][price]" value="' . $n('price') . '"> '
        . ' Aufpreis für Text hinten € <input type="text" inputmode="decimal" class="small-text" name="cfg[shirt][name_price]" value="' . $n('name_price') . '">'
        . ' <span class="description">(0 = ohne Aufpreis)</span></td></tr>'
        . '<tr><th>Text hinten</th><td>höchstens <input type="number" min="1" max="40" class="small-text" name="cfg[shirt][name_max]" value="' . (int) $s['name_max'] . '"> Zeichen; '
        . 'höchstens <input type="number" min="1" max="20" class="small-text" name="cfg[shirt][max]" value="' . (int) $s['max'] . '"> Shirts pro Anmeldung</td></tr>'
        . '<tr><th>Bestellbar bis</th><td><input type="date" name="cfg[shirt][until]" value="' . esc_attr($s['until']) . '">'
        . '<p class="description">Leer = 14 Tage vor dem letzten Eventtag. Aktuell: <strong>' . esc_html($until ? wp_date('d.m.Y', $until) : 'ohne Frist (kein letzter Eventtag eingetragen)') . '</strong>. '
        . 'Danach verschwindet der Shirt-Teil aus dem Formular; im Backend lassen sich Shirts weiter eintragen.</p></td></tr>'
        . '<tr><th>Infotext DE / EN</th><td><div class="swpa-two"><label>Deutsch<textarea name="cfg[shirt][info_de]" rows="3">' . esc_textarea($s['info_de']) . '</textarea></label>'
        . '<label>Englisch<textarea name="cfg[shirt][info_en]" rows="3">' . esc_textarea($s['info_en']) . '</textarea></label></div>'
        . '<p class="description">z.B. Material, Farbe, Größentabelle, Lieferung beim Event.</p></td></tr>'
        . '<tr><th>Größentabelle DE / EN</th><td><div class="swpa-two"><label>Deutsch<textarea name="cfg[shirt][sizes_de]" rows="4" placeholder="leer = Standardtabelle Bella+Canvas 3001">' . esc_textarea($s['sizes_de']) . '</textarea></label>'
        . '<label>Englisch<textarea name="cfg[shirt][sizes_en]" rows="4">' . esc_textarea($s['sizes_en']) . '</textarea></label></div>'
        . '<p class="description">Nur beim TdS-Eventshirt. Eine Größe je Zeile, Spalten mit | trennen, z. B. „M | 51 | 73,5“. Erste Zeile = Kopfzeile. Leer = Standardtabelle (Herstellerangaben, bitte prüfen).</p></td></tr>'
        . '<tr><th>Material DE / EN</th><td><div class="swpa-two"><label>Deutsch<textarea name="cfg[shirt][material_de]" rows="3">' . esc_textarea($s['material_de']) . '</textarea></label>'
        . '<label>Englisch<textarea name="cfg[shirt][material_en]" rows="3">' . esc_textarea($s['material_en']) . '</textarea></label></div>'
        . '<p class="description">Nur beim TdS-Eventshirt. Leer = Standardtext (bitte prüfen).</p></td></tr>'
        . '<tr><th>Mockups</th><td><div class="swpa-two">' . $media('img_front', 'Bild vorne') . $media('img_back', 'Bild hinten') . '</div>'
        . '<p class="description">Auf dem Bild hinten erscheint beim Tippen der Text als Vorschau. Position = Mitte des Textes in % der Bildbreite/-höhe, Größe in % der Bildbreite.</p>'
        . 'Text: links <input type="text" class="small-text" name="cfg[shirt][text_x]" value="' . $n('text_x') . '"> % · oben <input type="text" class="small-text" name="cfg[shirt][text_y]" value="' . $n('text_y') . '"> % · '
        . 'Größe <input type="text" class="small-text" name="cfg[shirt][text_size]" value="' . $n('text_size') . '"> % · Farbe <input type="color" name="cfg[shirt][text_color]" value="' . esc_attr($s['text_color']) . '"></td></tr>'
        . '</tbody></table>';
    swpa_admin_repeater('shirt_cuts', 'Shirt: Schnitte und Größen', [
        ['Deutsch', fn($r, $p) => $hid($r, $p) . $in("{$p}[de]", $r['de'] ?? '', 'placeholder="Unisex"')],
        ['Englisch', fn($r, $p) => $in("{$p}[en]", $r['en'] ?? '', 'placeholder="Unisex"')],
        ['Größen (mit Komma getrennt)', fn($r, $p) => $in("{$p}[sizes]", implode(', ', (array) ($r['sizes'] ?? [])), 'class="large-text" placeholder="XS, S, M, L, XL, XXL"')],
    ], $s['cuts'], ['key' => '', 'de' => '', 'en' => '', 'sizes' => []], 'Zeilen ohne deutschen Text oder ohne Größen werden beim Speichern entfernt.');
}

/** Delete an event with all its registrations (only inactive events). */
function swpa_admin_event_delete_box(array $cfg): void {
    $ids = swpa_reg_ids($cfg['id']);
    $inv = 0;
    foreach ($ids as $rid) {
        $inv += get_post_meta($rid, '_swpa_invoice', true) ? 1 : 0;
    }
    echo '<h2 id="swpa-evdelete">Event löschen</h2>';
    if (!empty($cfg['active'])) {
        echo '<p class="description">Nur inaktive Events lassen sich löschen: oben „Anmeldung aktiv“ abschalten und speichern.</p>';
        return;
    }
    echo '<p>Löscht das Event mit allen ' . count($ids) . ' Anmeldungen (davon ' . $inv . ' mit Rechnung) endgültig. Gedacht für Test-Events. '
        . 'Rechnungsnummern werden nicht neu vergeben. Nach einem echten Event stattdessen oben „Anmeldedaten löschen“ nutzen (Rechnungsangaben bleiben).</p>'
        . str_replace('>Löschen</button>', '>Event endgültig löschen</button>', swpa_admin_event_delete_button($cfg));
}

function swpa_admin_event_delete(): void {
    swpa_admin_event_guard('swpa_event_delete');
    $id = (int) ($_POST['event_id'] ?? 0);
    $cfg = swpa_event_cfg($id);
    if (!$cfg) {
        wp_safe_redirect(swpa_admin_events_url(['msg' => 'notfound']));
        exit;
    }
    if (!empty($cfg['active'])) {
        wp_safe_redirect(swpa_admin_events_url(['edit' => $id, 'msg' => 'evactive']));
        exit;
    }
    if (trim(sanitize_text_field(wp_unslash((string) ($_POST['confirm'] ?? '')))) !== swpa_event_confirm_word($cfg + ['id' => $id])) {
        wp_safe_redirect(add_query_arg('msg', 'evconfirm', wp_get_referer() ?: swpa_admin_events_url()));
        exit;
    }
    foreach (swpa_reg_ids($id) as $rid) {
        wp_delete_post($rid, true);
    }
    wp_delete_post($id, true);
    if (function_exists('swpa_page_cache_purge')) {
        swpa_page_cache_purge();
    }
    wp_safe_redirect(swpa_admin_events_url(['msg' => 'evdeleted']));
    exit;
}

function swpa_admin_event_purge_box(array $cfg): void {
    $fmt = fn($ts) => wp_date('d.m.Y', $ts);
    $end = swpa_event_end_ts($cfg);
    $due = swpa_event_purge_due_ts($cfg);
    $n = count(swpa_reg_ids($cfg['id']));
    echo '<h2 id="swpa-purge">Datenschutz: Anmeldedaten löschen</h2><p>Laut Datenschutzhinweisen werden die Anmeldedaten '
        . SWPA_RETENTION_MONTHS . ' Monate nach dem Event gelöscht. Rechnungen sind ausgenommen: Bei Anmeldungen mit Rechnung bleiben nur die '
        . 'Angaben auf der Rechnung (Name, Verein, Rechnungsadresse, Positionen, Betrag, Zahlungsart, bezahlt); E-Mail, Nationalität, '
        . 'DDHF-Kategorie, HEMA-Ratings-ID, Notfallkontakt, Anmerkung, Antworten, Zustimmungen, interne Notiz, Mail-Verlauf und Check-in werden gelöscht. '
        . 'Anmeldungen ohne Rechnung werden ganz gelöscht.</p>';
    if (!empty($cfg['purged'])) {
        echo '<p><strong>Gelöscht am ' . esc_html(wp_date('d.m.Y', strtotime($cfg['purged']))) . '.</strong></p>';
    }
    if (!$end) {
        echo '<p class="description">Bitte oben den letzten Eventtag eintragen und speichern.</p>';
        return;
    }
    echo '<p>Eventende: ' . esc_html($fmt($end)) . ' · Löschen fällig ab: <strong>' . esc_html($fmt($due)) . '</strong> · Anmeldungen gespeichert: ' . $n . '</p>';
    if (empty($cfg['purged'])) {
        echo '<p class="description">Erinnerung per E-Mail an ' . esc_html(swpa_purge_reminder_to()) . ': '
            . esc_html(implode(' und ', array_map(fn($d) => $d . ' Tage', SWPA_REMINDER_DAYS))) . ' vor der Frist, danach wöchentlich, bis gelöscht ist.</p>';
    }
    if (time() < $end || !$n) {
        echo '<p class="description">' . (!$n ? 'Keine Anmeldungen gespeichert.' : 'Löschen ist ab dem Tag nach dem Event möglich.') . '</p>';
        return;
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-purge-form">';
    wp_nonce_field('swpa_event_purge');
    echo '<input type="hidden" name="action" value="swpa_event_purge"><input type="hidden" name="event_id" value="' . (int) $cfg['id'] . '">'
        . '<p>Vorher ggf. den CSV-Export für die Ergebnisübermittlung sichern. </p>'
        . '<button type="submit" class="button button-secondary swpa-purge-btn">Anmeldedaten dieses Events jetzt löschen</button>'
        . (time() < $due ? ' <span class="description">(Frist noch nicht abgelaufen – früheres Löschen ist erlaubt.)</span>' : '') . '</form>';
}
