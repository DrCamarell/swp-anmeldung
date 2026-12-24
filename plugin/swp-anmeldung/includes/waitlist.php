<?php
/**
 * Capacity per ticket type and a waiting list.
 * - Event setting 'type_caps' (type key => max. active tickets of that type, 0/missing = unlimited).
 * - Waiting list entries are kept in the event's post meta '_swpa_wait'; the organisers invite people by mail when a place is free,
 *   the person then registers normally on the form (no automatic reservation).
 */
if (!defined('ABSPATH')) {
    exit;
}

const SWPA_WAIT_MAX = 500;

/** Active (not cancelled) tickets per ticket type of an event. */
function swpa_type_counts(int $event_id): array {
    $n = [];
    foreach (swpa_reg_ids($event_id) as $id) {
        if (get_post_meta($id, '_swpa_status', true) === 'cancelled') {
            continue;
        }
        $t = get_post_meta($id, '_swpa_type', true) ?: 'participant';
        $n[$t] = ($n[$t] ?? 0) + 1;
    }
    return $n;
}

function swpa_type_cap(array $cfg, string $type): int {
    return max(0, (int) (($cfg['type_caps'] ?? [])[$type] ?? 0));
}

/** Sanitise the 'type_caps' field from the event editor. */
function swpa_type_caps_clean($raw): array {
    $out = [];
    foreach (SWPA_TYPES as $k => $l) {
        $v = is_array($raw) ? (int) ($raw[$k] ?? 0) : 0;
        if ($v > 0) {
            $out[$k] = min(100000, $v);
        }
    }
    return $out;
}

/* ---------- storage ---------- */

function swpa_wait_get(int $event_id): array {
    $w = get_post_meta($event_id, '_swpa_wait', true);
    return is_array($w) ? array_values($w) : [];
}

function swpa_wait_save(int $event_id, array $list): void {
    update_post_meta($event_id, '_swpa_wait', array_values($list));
}

/** Remove all waiting list entries (retention period over). */
function swpa_wait_purge(int $event_id): int {
    $n = count(swpa_wait_get($event_id));
    delete_post_meta($event_id, '_swpa_wait');
    return $n;
}

/**
 * Add a person. Returns ['ok' => true, 'pos' => n, 'dup' => bool] or ['ok' => false, 'error' => text].
 * $in: first, last, email, note, lang, page (URL of the form page), wish (text).
 */
function swpa_wait_add(array $cfg, array $in, string $lang): array {
    $s = fn($k, $max) => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_scalar($in[$k] ?? null) ? (string) $in[$k] : '')), 0, $max);
    $first = $s('first', 80);
    $last = $s('last', 80);
    $email = sanitize_email($s('email', 120));
    if ($first === '' || $last === '' || !is_email($email)) {
        return ['ok' => false, 'error' => swpa_t($lang, 'Bitte Vor- und Nachname und eine gültige E-Mail-Adresse angeben.', 'Please enter first and last name and a valid e-mail address.')];
    }
    $page = esc_url_raw((string) ($in['page'] ?? ''));
    if ($page !== '' && wp_parse_url($page, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) {
        $page = '';
    }
    swpa_lock('wait');
    try {
        $list = swpa_wait_get($cfg['id']);
        foreach ($list as $i => $e) {
            if (strcasecmp($e['email'], $email) === 0 && empty($e['done'])) {
                return ['ok' => true, 'pos' => $i + 1, 'dup' => true];
            }
        }
        if (count($list) >= SWPA_WAIT_MAX) {
            return ['ok' => false, 'error' => swpa_t($lang, 'Die Warteliste ist voll.', 'The waiting list is full.')];
        }
        $list[] = ['id' => wp_generate_password(10, false), 'ts' => time(), 'first' => $first, 'last' => $last, 'email' => $email,
                   'note' => $s('note', 300), 'lang' => $lang, 'page' => $page, 'invited' => 0, 'done' => false]
            + (!empty($cfg['gift']) && !empty($in['gift']) ? ['gift' => true] : []);   // name = gifted person, e-mail = giver
        swpa_wait_save($cfg['id'], $list);
        $pos = count($list);
    } finally {
        swpa_unlock('wait');
    }
    return ['ok' => true, 'pos' => $pos, 'dup' => false];
}

/** Position among the people still waiting (not yet invited, not done). */
function swpa_wait_open_count(int $event_id): int {
    return count(array_filter(swpa_wait_get($event_id), fn($e) => empty($e['done'])));
}

/* ---------- mails ---------- */

/** Gift entries carry the gifted person's name but the giver's address: do not greet the giver with that name. */
function swpa_wait_gift_text(string $body, array $e): string {
    if (empty($e['gift'])) {
        return $body;
    }
    $name = trim($e['first'] . ' ' . $e['last']);
    return str_replace(["Hallo {$e['first']},\n\n", "Hello {$e['first']},\n\n"],
        ["Hallo,\n\nes geht um das Geschenkticket für $name.\n\n", "Hello,\n\nthis is about the gift ticket for $name.\n\n"], $body);
}

function swpa_wait_mail_confirm(array $cfg, array $e): void {
    $lang = $e['lang'];
    $title = swpa_t($lang, $cfg['title_de'], $cfg['title_en'] ?: $cfg['title_de']);
    $body = swpa_t($lang,
        "Hallo {$e['first']},\n\ndu stehst jetzt auf der Warteliste für „{$title}“. Sobald ein Platz frei wird, melden wir uns bei dir per E-Mail; dann kannst du dich ganz normal anmelden. Ein Platz ist bis dahin nicht reserviert.\n\nViele Grüße\ndas Orga-Team",
        "Hello {$e['first']},\n\nyou are now on the waiting list for \"$title\". As soon as a place becomes free we will e-mail you; you can then register as usual. No place is reserved until then.\n\nBest regards\nthe organising team");
    wp_mail($e['email'], swpa_t($lang, "Warteliste: $title", "Waiting list: $title"), swpa_wait_gift_text($body, $e), swpa_mail_headers());
}

/** Invitation text; {link} = form page. */
function swpa_wait_invite_text(array $cfg, array $e): array {
    $lang = $e['lang'];
    $title = swpa_t($lang, $cfg['title_de'], $cfg['title_en'] ?: $cfg['title_de']);
    $link = $e['page'] !== '' ? $e['page'] : home_url('/');
    $subject = swpa_t($lang, "Platz frei: $title", "A place is free: $title");
    $body = swpa_t($lang,
        "Hallo {$e['first']},\n\nbei „{$title}“ ist ein Platz frei geworden. Du kannst dich jetzt hier anmelden:\n$link\n\nBitte melde dich möglichst bald an, wir können den Platz nicht lange freihalten; sonst geht er an die nächste Person auf der Warteliste.\n\nViele Grüße\ndas Orga-Team",
        "Hello {$e['first']},\n\na place has become free for \"$title\". You can register here now:\n$link\n\nPlease register soon – we cannot hold the place for long; otherwise it goes to the next person on the waiting list.\n\nBest regards\nthe organising team");
    return [$subject, swpa_wait_gift_text($body, $e)];
}

/** Invite one entry (mail + mark). Returns true when the mail was sent. */
function swpa_wait_invite(array $cfg, string $entry_id): bool {
    $list = swpa_wait_get($cfg['id']);
    foreach ($list as $i => $e) {
        if ($e['id'] === $entry_id) {
            [$subject, $body] = swpa_wait_invite_text($cfg, $e);
            if (!wp_mail($e['email'], $subject, $body, swpa_mail_headers())) {
                return false;
            }
            $list[$i]['invited'] = time();
            swpa_wait_save($cfg['id'], $list);
            return true;
        }
    }
    return false;
}

/* ---------- public endpoint ---------- */

add_action('rest_api_init', function () {
    register_rest_route('swpa/v1', '/waitlist', ['methods' => 'POST', 'callback' => 'swpa_rest_waitlist', 'permission_callback' => '__return_true']);
});

function swpa_rest_waitlist(WP_REST_Request $req) {
    $in = $req->get_json_params() ?: $req->get_body_params();
    $lang = swpa_lang($in['lang'] ?? 'de');
    if (!empty($in['website'])) {
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => 'spam']], 400);
    }
    $key = 'swpa_wl_' . swpa_ip_key();
    $n = (int) get_transient($key);
    if ($n >= 5) {
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => swpa_t($lang, 'Zu viele Einträge von diesem Anschluss. Bitte später erneut versuchen.', 'Too many entries from this connection. Please try again later.')]], 429);
    }
    $cfg = swpa_event_by_slug((string) ($in['event'] ?? ''));
    if (!$cfg) {
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => 'Event?']], 404);
    }
    $res = swpa_wait_add($cfg, $in, $lang);
    if (!$res['ok']) {
        return new WP_REST_Response(['ok' => false, 'errors' => ['form' => $res['error']]], 422);
    }
    set_transient($key, $n + 1, HOUR_IN_SECONDS);
    if (empty($res['dup'])) {
        $list = swpa_wait_get($cfg['id']);
        swpa_wait_mail_confirm($cfg, end($list));
    }
    return new WP_REST_Response(['ok' => true, 'message' => swpa_t($lang,
        'Du stehst jetzt auf der Warteliste. Wir melden uns per E-Mail, sobald ein Platz frei wird (bitte auch den Spam-Ordner im Blick behalten).',
        'You are on the waiting list now. We will e-mail you as soon as a place is free (please also check your spam folder).')], 200);
}

/* ---------- admin ---------- */

add_action('admin_post_swpa_wait_action', function () {
    swpa_admin_check();
    check_admin_referer('swpa_wait_action');
    $cfg = swpa_event_cfg((int) ($_POST['event'] ?? 0));
    if (!$cfg) {
        wp_die('Event nicht gefunden.');
    }
    $act = sanitize_key((string) ($_POST['wact'] ?? ''));
    $id = sanitize_text_field(wp_unslash((string) ($_POST['entry'] ?? '')));
    $msg = '';
    if ($act === 'invite') {
        $msg = swpa_wait_invite($cfg, $id) ? 'invited' : 'failed';
    } elseif (in_array($act, ['done', 'undone', 'remove'], true)) {
        $list = swpa_wait_get($cfg['id']);
        foreach ($list as $i => $e) {
            if ($e['id'] === $id) {
                if ($act === 'remove') {
                    unset($list[$i]);
                } else {
                    $list[$i]['done'] = $act === 'done';
                }
            }
        }
        swpa_wait_save($cfg['id'], $list);
        $msg = $act;
    }
    wp_safe_redirect(swpa_admin_url('swpa-wait', ['event' => $cfg['id'], 'msg' => $msg]));
    exit;
});

function swpa_admin_wait_page(): void {
    swpa_admin_check();
    $cfg = swpa_admin_event();
    echo '<div class="wrap swpa-admin"><h1>Warteliste</h1>';
    if (!$cfg) {
        echo '<p>Noch kein Event angelegt.</p></div>';
        return;
    }
    swpa_admin_event_select($cfg, 'swpa-wait');
    $labels = ['invited' => 'Einladung verschickt.', 'failed' => 'Mail konnte nicht verschickt werden.', 'done' => 'Als erledigt markiert.', 'undone' => 'Wieder auf wartend gesetzt.', 'remove' => 'Eintrag gelöscht.'];
    $m = sanitize_key((string) ($_GET['msg'] ?? ''));
    if (isset($labels[$m])) {
        echo '<div class="notice notice-' . ($m === 'failed' ? 'error' : 'success') . ' is-dismissible"><p>' . esc_html($labels[$m]) . '</p></div>';
    }
    $counts = swpa_type_counts($cfg['id']);
    $caps = [];
    foreach (SWPA_TYPES as $k => $l) {
        if (swpa_type_cap($cfg, $k) > 0) {
            $caps[] = esc_html($l) . ': <strong>' . (int) ($counts[$k] ?? 0) . ' / ' . swpa_type_cap($cfg, $k) . '</strong>';
        }
    }
    echo '<p>' . ($caps ? 'Ticketarten mit Obergrenze: ' . implode(' · ', $caps) . ' · ' : 'Keine Obergrenze je Ticketart gesetzt · ')
        . '<a href="' . esc_url(swpa_admin_url('swpa-events', ['edit' => $cfg['id']])) . '">Einstellungen im Event</a></p>'
        . '<p class="description">Die Leute tragen sich im Formular ein, sobald etwas ausgebucht ist. Wird ein Platz frei (z. B. durch Storno), schickst du per Klick „Platz frei“ eine Einladungsmail; die Person meldet sich dann ganz normal an. Der Platz ist nicht reserviert.</p>';
    $list = swpa_wait_get($cfg['id']);
    if (!$list) {
        echo '<p>Die Warteliste ist leer.</p></div>';
        return;
    }
    $btn = function (string $act, string $id, string $label, string $cls = '') use ($cfg) {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">' . wp_nonce_field('swpa_wait_action', '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="swpa_wait_action"><input type="hidden" name="event" value="' . (int) $cfg['id'] . '">'
            . '<input type="hidden" name="wact" value="' . esc_attr($act) . '"><input type="hidden" name="entry" value="' . esc_attr($id) . '">'
            . '<button class="button ' . $cls . '">' . esc_html($label) . '</button></form> ';
    };
    echo '<table class="widefat striped"><thead><tr><th>#</th><th>Eingetragen</th><th>Name</th><th>E-Mail</th><th>Hinweis</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($list as $i => $e) {
        $st = !empty($e['done']) ? 'erledigt' : ($e['invited'] ? 'eingeladen ' . esc_html(wp_date('d.m. H:i', $e['invited'])) : 'wartet');
        echo '<tr' . (!empty($e['done']) ? ' style="opacity:.55"' : '') . '><td>' . ($i + 1) . '</td><td>' . esc_html(wp_date('d.m.Y H:i', $e['ts'])) . '</td><td>'
            . esc_html($e['first'] . ' ' . $e['last']) . '</td><td>' . esc_html($e['email']) . '</td><td>' . esc_html($e['note']) . '</td><td>' . $st . '</td><td>'
            . (empty($e['done']) ? $btn('invite', $e['id'], $e['invited'] ? 'Erneut einladen' : 'Platz frei – einladen', 'button-primary') . $btn('done', $e['id'], 'Erledigt') : $btn('undone', $e['id'], 'Wieder wartend'))
            . $btn('remove', $e['id'], 'Löschen') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
