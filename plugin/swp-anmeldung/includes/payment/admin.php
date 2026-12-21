<?php
/* Backend page Anmeldungen → Zahlungsabgleich: upload (CAMT or MT940), tabs, actions, manual allocation, import log, settings. */

defined('ABSPATH') || exit;

const SWPA_PAY_TABS = ['review' => 'Zu prüfen', 'assigned' => 'Zugeordnet', 'unmatched' => 'Nicht zuordenbar', 'ignored' => 'Ignoriert',
                       'refund' => 'Zu erstatten', 'log' => 'Importprotokoll', 'settings' => 'Einstellungen'];

add_action('admin_menu', function () {
    add_submenu_page('swpa', 'Zahlungsabgleich', 'Zahlungsabgleich', SWPA_CAP, 'swpa-pay', 'swpa_pay_page');
}, 20);

add_action('admin_enqueue_scripts', function ($hook) {
    if (str_contains((string) $hook, 'swpa-pay')) {
        wp_enqueue_style('swpa-admin', SWPA_URL . 'assets/admin.css', [], SWPA_VERSION);
    }
});

function swpa_pay_url(array $args = []): string {
    return add_query_arg($args, admin_url('admin.php?page=swpa-pay'));
}

/** "40,00" / "40.00" / "40" -> cents, null if not a positive amount. */
function swpa_pay_parse_eur(string $s): ?int {
    $s = str_replace([' ', '€', "\u{00A0}"], '', trim($s));
    if (preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/', $s)) {
        $s = str_replace('.', '', $s);
    }
    $s = str_replace(',', '.', $s);
    if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $s, $m)) {
        return null;
    }
    return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
}

function swpa_pay_iban_short(string $iban): string {
    return strlen($iban) > 8 ? substr($iban, 0, 4) . ' … ' . substr($iban, -4) : $iban;
}

function swpa_pay_reg_link(int $id, string $label = ''): string {
    $r = swpa_reg_get($id);
    if (!$r) {
        return '<em>Anmeldung #' . $id . ' (gelöscht)</em>';
    }
    $url = swpa_admin_url('swpa-edit', ['id' => $id, 'event' => $r['event']]);
    $state = swpa_pay_state($r);
    return '<a href="' . esc_url($url) . '">' . esc_html($label !== '' ? $label : swpa_pay_reg_label($r)) . '</a>'
        . ' <span class="swpa-paystate swpa-paystate-' . esc_attr($state['key']) . '">' . esc_html($state['label']) . '</span>'
        . (!empty($r['test']) ? ' <span class="swpa-test-tag">TEST</span>' : '');
}

/* ---------- upload (processed right here, the file is deleted afterwards, nothing goes to the uploads folder) ---------- */

function swpa_pay_handle_upload($f): array {
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        return ['error' => in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Die Datei ist zu groß für den Server.' : 'Keine Datei hochgeladen.'];
    }
    $tmp = (string) $f['tmp_name'];
    try {
        $name = sanitize_file_name(wp_unslash((string) $f['name']));
        if ((int) $f['size'] > SWPA_PAY_MAX_UPLOAD || filesize($tmp) > SWPA_PAY_MAX_UPLOAD) {
            return ['error' => 'Die Datei ist zu groß (höchstens ' . size_format(SWPA_PAY_MAX_UPLOAD) . ').'];
        }
        if (!preg_match('/\.(xml|zip|sta|mta|mt940|940|txt)$/i', $name)) {
            return ['error' => 'Bitte einen Kontoauszug als MT940 (.sta, .mta, .txt) oder CAMT (.xml, .zip) hochladen.'];
        }
        return swpa_pay_import(SWPA_Camt_Source::fromFile($tmp, $name));
    } catch (SWPA_Camt_Exception $e) {
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        return ['error' => 'Die Datei konnte nicht gelesen werden.'];
    } finally {
        @unlink($tmp);
    }
}

function swpa_pay_upload_result(array $r): void {
    if (!empty($r['error'])) {
        echo '<div class="notice notice-error"><p><strong>Import fehlgeschlagen:</strong> ' . esc_html($r['error']) . '</p></div>';
        return;
    }
    $sk = $r['skipped_detail'] ?? [];
    echo '<div class="notice notice-success swpa-pay-result"><p><strong>Import „' . esc_html($r['file_name']) . '“:</strong> '
        . (int) $r['credits'] . ' Gutschriften gelesen – ' . (int) $r['new_tx'] . ' neu (davon ' . (int) $r['auto'] . ' automatisch zugeordnet, '
        . (int) $r['review'] . ' zu prüfen, ' . (int) $r['unmatched'] . ' nicht zuordenbar), ' . (int) $r['duplicates'] . ' schon importiert, '
        . (int) $r['skipped'] . ' ohne Bezug zu einer Anmeldung (nicht gespeichert). Nicht berücksichtigt: ' . (int) ($sk['debit'] ?? 0)
        . ' Abbuchungen, ' . (int) ($sk['pending'] ?? 0) . ' nicht gebuchte, ' . (int) ($sk['currency'] ?? 0) . ' in Fremdwährung.</p>';
    if (!empty($r['skipped_list'])) {
        echo '<details><summary>Eingänge ohne Bezug anzeigen (nur jetzt sichtbar, werden nicht gespeichert)</summary><table class="widefat striped swpa-pay-skipped"><tbody>';
        foreach ($r['skipped_list'] as $s) {
            echo '<tr><td>' . esc_html(swpa_pay_date((string) $s['date'])) . '</td><td>' . esc_html($s['name']) . '</td><td class="num">'
                . esc_html(SWPA_Pay_Matcher::eur((int) $s['cents'])) . '</td><td>' . esc_html($s['purpose']) . '</td></tr>';
        }
        echo '</tbody></table><p class="description">Gehört doch eine davon zu einer Anmeldung, die Anmeldung von Hand als bezahlt markieren – '
            . 'oder ein Stichwort unter „Einstellungen“ ergänzen und die Datei erneut hochladen.</p></details>';
    }
    echo '</div>';
}

function swpa_pay_date(string $d): string {
    $ts = $d !== '' ? strtotime($d) : false;
    return $ts ? wp_date('d.m.Y', $ts) : '';
}

/* ---------- page ---------- */

function swpa_pay_page(): void {
    swpa_admin_check();
    $result = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['swpa_pay_upload'])) {
        check_admin_referer('swpa_pay_upload');
        $result = swpa_pay_handle_upload($_FILES['camt'] ?? null);
    }
    $assign = (int) ($_GET['assign'] ?? 0);
    echo '<div class="wrap swpa-admin swpa-pay"><h1>Zahlungsabgleich</h1>';
    swpa_admin_notice();
    if ($assign) {
        swpa_pay_assign_page($assign);
        echo '</div>';
        return;
    }
    if ($result) {
        swpa_pay_upload_result($result);
    }
    echo '<form method="post" enctype="multipart/form-data" class="swpa-pay-upload" action="' . esc_url(swpa_pay_url()) . '">';
    wp_nonce_field('swpa_pay_upload');
    echo '<input type="hidden" name="swpa_pay_upload" value="1"><input type="hidden" name="MAX_FILE_SIZE" value="' . SWPA_PAY_MAX_UPLOAD . '">'
        . '<label><strong>Kontoauszug hochladen</strong> (MT940 als .sta/.mta/.txt oder CAMT.053/.052 als .xml/.zip, höchstens ' . esc_html(size_format(SWPA_PAY_MAX_UPLOAD)) . '): '
        . '<input type="file" name="camt" accept=".sta,.mta,.txt,.mt940,.940,.xml,.zip" required></label> <button class="button button-primary">Importieren</button>'
        . '<p class="description">Nur gebuchte Gutschriften in Euro werden verarbeitet. Die Datei wird nur kurz gelesen und nicht gespeichert; '
        . 'Eingänge ohne Bezug zu einer Anmeldung (z.B. Mitgliedsbeiträge) werden nicht gespeichert. Mehrfach hochladen schadet nicht (Duplikate werden erkannt).</p></form>';
    $counts = swpa_pay_counts();
    $tab = sanitize_key((string) ($_GET['tab'] ?? 'review'));
    $tab = isset(SWPA_PAY_TABS[$tab]) ? $tab : 'review';
    echo '<nav class="nav-tab-wrapper">';
    foreach (SWPA_PAY_TABS as $k => $l) {
        $n = $counts[$k] ?? null;
        echo '<a class="nav-tab' . ($k === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url(swpa_pay_url(['tab' => $k])) . '">' . esc_html($l)
            . ($n !== null ? ' <span class="count">(' . (int) $n . ')</span>' : '') . '</a>';
    }
    echo '</nav>';
    match ($tab) {
        'log' => swpa_pay_log_table(),
        'settings' => swpa_pay_settings_form(),
        default => swpa_pay_tx_table($tab),
    };
    echo '</div>';
}

function swpa_pay_tx_rows(string $tab, int $limit = 300): array {
    global $wpdb;
    $t = swpa_pay_table('tx');
    $where = match ($tab) {
        'assigned' => "status IN ('auto', 'done')",
        'refund' => "refund_cents > 0 AND status IN ('auto', 'done')",
        default => $wpdb->prepare('status = %s', $tab),
    };
    $order = $tab === 'refund' ? 'refund_done IS NOT NULL, booking_date DESC, id DESC' : 'booking_date DESC, id DESC';
    $rows = (array) $wpdb->get_results("SELECT * FROM $t WHERE $where ORDER BY $order LIMIT " . (int) $limit, ARRAY_A);
    foreach ($rows as $i => $r) {
        $rows[$i]['proposal'] = json_decode((string) $r['proposal'], true) ?: [];
    }
    return $rows;
}

function swpa_pay_action_button(int $tx, string $do, string $label, string $class = 'button', string $confirm = ''): string {
    return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-inline-form"' . ($confirm !== '' ? ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ')"' : '') . '>'
        . wp_nonce_field('swpa_pay_' . $tx, '_wpnonce', true, false) . '<input type="hidden" name="action" value="swpa_pay_action">'
        . '<input type="hidden" name="tx" value="' . $tx . '"><input type="hidden" name="do" value="' . esc_attr($do) . '">'
        . '<input type="hidden" name="tab" value="' . esc_attr(sanitize_key((string) ($_GET['tab'] ?? 'review'))) . '">'
        . '<button class="' . esc_attr($class) . '">' . esc_html($label) . '</button></form>';
}

function swpa_pay_tx_table(string $tab): void {
    $rows = swpa_pay_tx_rows($tab);
    $help = [
        'review' => 'Vorschläge des Abgleichs. „Vorschlag annehmen“ bucht wie vorgeschlagen; „Zuordnen …“ zum Ändern oder Aufteilen.',
        'assigned' => 'Zugeordnete Zahlungen. „Rückgängig“ löst die Zuordnung (der Haken „bezahlt“ wird nur zurückgenommen, wenn der Abgleich ihn gesetzt hat).',
        'unmatched' => 'Eingänge, die laut Verwendungszweck zu einem Event gehören, aber keiner Anmeldung zugeordnet werden konnten.',
        'ignored' => 'Ignorierte Eingänge (z.B. private Zahlungen).',
        'refund' => 'Überzahlungen und Zahlungen auf stornierte Anmeldungen. Bitte von Hand überweisen und dann als erledigt markieren.',
    ];
    echo '<p class="description">' . esc_html($help[$tab] ?? '') . '</p>';
    if (!$rows) {
        echo '<p>Keine Einträge.</p>';
        return;
    }
    echo '<table class="widefat striped swpa-pay-table"><thead><tr><th>Datum</th><th>Auftraggeber*in</th><th class="num">Betrag</th><th>Verwendungszweck</th>'
        . '<th>' . ($tab === 'assigned' || $tab === 'refund' ? 'Zuordnung' : 'Vorschlag') . '</th><th>Aktionen</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $p = swpa_pay_live_proposal($r['proposal']);
        $anon = !empty($r['anonymized']);
        echo '<tr data-tx="' . $id . '"><td>' . esc_html(swpa_pay_date((string) $r['booking_date'])) . '</td>'
            . '<td>' . esc_html($anon ? '(anonymisiert)' : $r['name']) . ($r['name2'] !== '' ? '<br><small>für ' . esc_html($r['name2']) . '</small>' : '')
            . ($r['iban'] !== '' ? '<br><small class="swpa-iban">' . esc_html($tab === 'refund' ? trim(chunk_split($r['iban'], 4, ' ')) : swpa_pay_iban_short($r['iban'])) . '</small>' : '') . '</td>'
            . '<td class="num">' . esc_html(SWPA_Pay_Matcher::eur((int) $r['amount_cents'])) . '</td>'
            . '<td class="swpa-purpose">' . esc_html((string) $r['purpose']) . '</td><td>';
        if (in_array($r['status'], ['auto', 'done'], true)) {
            foreach (swpa_pay_tx_allocs($id) as $a) {
                echo '<div>' . esc_html(SWPA_Pay_Matcher::eur((int) $a['amount_cents'])) . ' → ' . swpa_pay_reg_link((int) $a['reg_id'])
                    . ' <small>(' . ($a['kind'] === 'auto' ? 'automatisch' : 'bestätigt') . ')</small></div>';
            }
        } else {
            foreach ((array) ($p['alloc'] ?? []) as [$rid, $c]) {
                echo '<div>' . esc_html(SWPA_Pay_Matcher::eur((int) $c)) . ' → ' . swpa_pay_reg_link((int) $rid) . '</div>';
            }
            if (empty($p['alloc'])) {
                foreach ((array) ($p['related'] ?? []) as $rid) {
                    echo '<div>möglich: ' . swpa_pay_reg_link((int) $rid) . '</div>';
                }
            }
        }
        $refund = in_array($r['status'], ['auto', 'done'], true) ? (int) $r['refund_cents'] : (int) ($p['refund_cents'] ?? 0);
        if ($refund > 0) {
            echo '<div class="swpa-refund">Zu erstatten: <strong>' . esc_html(SWPA_Pay_Matcher::eur($refund)) . '</strong>'
                . ($r['refund_done'] ? ' – erledigt am ' . esc_html(swpa_pay_date((string) $r['refund_done'])) : '') . '</div>';
        }
        echo '<div class="swpa-reason">' . esc_html((string) ($p['reason'] ?? ''))
            . (!empty($p['confidence']) ? ' <span class="swpa-conf swpa-conf-' . esc_attr($p['confidence']) . '">Sicherheit: ' . esc_html(SWPA_PAY_CONFIDENCE[$p['confidence']] ?? '') . '</span>' : '')
            . '</div>';
        foreach (array_merge((array) ($p['notes'] ?? []), !empty($p['note_tx']) ? [$p['note_tx']] : []) as $n) {
            echo '<div class="swpa-note-line">' . esc_html((string) $n) . '</div>';
        }
        echo '</td><td class="swpa-pay-actions">';
        $assignUrl = swpa_pay_url(['assign' => $id]);
        if (in_array($r['status'], ['review', 'unmatched'], true)) {
            if (!empty($p['alloc'])) {
                echo swpa_pay_action_button($id, 'accept', 'Vorschlag annehmen', 'button button-primary');
            } elseif ($refund > 0) {
                echo swpa_pay_action_button($id, 'refund_all', 'Ganz erstatten', 'button');
            }
            echo '<a class="button" href="' . esc_url($assignUrl) . '">Zuordnen …</a>' . swpa_pay_action_button($id, 'ignore', 'Ignorieren', 'button-link');
        } elseif ($r['status'] === 'ignored') {
            echo swpa_pay_action_button($id, 'unignore', 'Wieder prüfen') . '<a class="button" href="' . esc_url($assignUrl) . '">Zuordnen …</a>';
        } else {
            if ($tab === 'refund' && $refund > 0) {
                echo $r['refund_done'] ? swpa_pay_action_button($id, 'refund_open', 'Erstattung wieder offen', 'button-link')
                                       : swpa_pay_action_button($id, 'refund_done', 'Als erstattet markieren', 'button button-primary');
            }
            echo swpa_pay_action_button($id, 'undo', 'Rückgängig', 'button-link', 'Zuordnung wirklich rückgängig machen?');
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
}

/* ---------- manual allocation ---------- */

/** Registrations for the manual allocation: search in name, club, e-mail, invoice numbers (all events). */
function swpa_pay_search_regs(string $q, array $first = []): array {
    $q = mb_strtolower(trim($q));
    $out = [];
    $ids = get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC']);
    $sums = swpa_pay_alloc_sums();
    foreach (array_unique(array_merge(array_map('intval', $first), $q !== '' ? array_map('intval', $ids) : [])) as $id) {
        $r = swpa_reg_get($id);
        if (!$r) {
            continue;
        }
        if ($q !== '' && !in_array($id, $first, true)) {
            $hist = implode(' ', array_column((array) (get_post_meta($id, '_swpa_invoice_history', true) ?: []), 'number'));
            $hay = mb_strtolower(implode(' ', [$r['data']['first'] ?? '', $r['data']['last'] ?? '', $r['data']['club'] ?? '', $r['data']['email'] ?? '',
                                                $r['data']['bill_name'] ?? '', $r['invoice']['number'] ?? '', $hist]));
            if (!str_contains($hay, $q)) {
                continue;
            }
        }
        $out[$id] = ['reg' => $r, 'state' => swpa_pay_state($r, $sums[$id] ?? 0)];
        if (count($out) >= 60) {
            break;
        }
    }
    return $out;
}

function swpa_pay_assign_page(int $tx_id): void {
    $tx = swpa_pay_tx($tx_id);
    $back = swpa_pay_url(['tab' => 'review']);
    if (!$tx) {
        echo '<p>Buchung nicht gefunden. <a href="' . esc_url($back) . '">Zurück</a></p>';
        return;
    }
    if (swpa_pay_tx_allocs($tx_id)) {
        echo '<p>Diese Buchung ist schon zugeordnet. Erst „Rückgängig“, dann neu zuordnen. <a href="' . esc_url(swpa_pay_url(['tab' => 'assigned'])) . '">Zurück</a></p>';
        return;
    }
    $q = sanitize_text_field(wp_unslash((string) ($_GET['q'] ?? '')));
    $p = swpa_pay_live_proposal($tx['proposal']);
    $first = array_map('intval', array_merge(array_column((array) ($p['alloc'] ?? []), 0), (array) ($p['related'] ?? [])));
    $pre = [];
    foreach ((array) ($p['alloc'] ?? []) as [$rid, $c]) {
        $pre[(int) $rid] = (int) $c;
    }
    echo '<p><a href="' . esc_url($back) . '">← Zurück zur Liste</a></p><h2>Buchung zuordnen</h2>'
        . '<table class="swpa-pay-txinfo"><tr><th>Datum</th><td>' . esc_html(swpa_pay_date((string) $tx['booking_date'])) . '</td></tr>'
        . '<tr><th>Auftraggeber*in</th><td>' . esc_html($tx['name']) . ($tx['iban'] !== '' ? ' (' . esc_html(swpa_pay_iban_short($tx['iban'])) . ')' : '') . '</td></tr>'
        . '<tr><th>Betrag</th><td><strong data-amount="' . (int) $tx['amount_cents'] . '">' . esc_html(SWPA_Pay_Matcher::eur($tx['amount_cents'])) . '</strong></td></tr>'
        . '<tr><th>Verwendungszweck</th><td>' . esc_html((string) $tx['purpose']) . '</td></tr></table>';
    echo '<form method="get" class="swpa-pay-search"><input type="hidden" name="page" value="swpa-pay"><input type="hidden" name="assign" value="' . $tx_id . '">'
        . '<input type="search" name="q" value="' . esc_attr($q) . '" placeholder="Name, Verein, E-Mail, Rechnungsnummer"> <button class="button">Anmeldungen suchen</button></form>';
    $regs = swpa_pay_search_regs($q, $first);
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-pay-assign">';
    wp_nonce_field('swpa_pay_assign_' . $tx_id);
    echo '<input type="hidden" name="action" value="swpa_pay_assign"><input type="hidden" name="tx" value="' . $tx_id . '">';
    if (!$regs) {
        echo '<p>' . ($q === '' ? 'Bitte nach der Anmeldung suchen.' : 'Keine Anmeldung gefunden.') . '</p>';
    } else {
        echo '<table class="widefat striped"><thead><tr><th>Zuordnen</th><th>Anmeldung</th><th>Verein</th><th class="num">Betrag</th><th>Status</th><th class="num">Betrag dieser Zahlung</th></tr></thead><tbody>';
        foreach ($regs as $id => ['reg' => $r, 'state' => $st]) {
            $val = $pre[$id] ?? min($st['rest'], $tx['amount_cents']);
            echo '<tr><td><input type="checkbox" name="regs[]" value="' . (int) $id . '"' . checked(isset($pre[$id]), true, false) . '></td>'
                . '<td>' . swpa_pay_reg_link((int) $id) . '</td><td>' . esc_html((string) ($r['data']['club'] ?? '')) . '</td>'
                . '<td class="num">' . esc_html(swpa_money($r['total'])) . '</td><td>' . esc_html($st['label']) . '</td>'
                . '<td class="num"><input type="text" class="swpa-eur" name="cents[' . (int) $id . ']" value="' . esc_attr(number_format($val / 100, 2, ',', '')) . '"> €</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<p>Was von der Zahlung übrig bleibt, landet unter „Zu erstatten“.</p>'
        . '<p><button class="button button-primary">Zuordnung speichern</button></p></form>';
}

/* ---------- actions ---------- */

add_action('admin_post_swpa_pay_action', function () {
    swpa_admin_check();
    $tx = (int) ($_POST['tx'] ?? 0);
    check_admin_referer('swpa_pay_' . $tx);
    $do = sanitize_key((string) ($_POST['do'] ?? ''));
    $t = swpa_pay_tx($tx);
    $ok = false;
    $msg = '';
    if ($t) {
        switch ($do) {
            case 'accept':
                $p = swpa_pay_live_proposal($t['proposal']);
                $ok = !empty($p['alloc']) && swpa_pay_apply($tx, (array) $p['alloc'], (int) ($p['refund_cents'] ?? 0), 'manual');
                $msg = 'Vorschlag angenommen.';
                break;
            case 'refund_all':
                $ok = swpa_pay_refund_all($tx);
                $msg = 'Zahlung steht unter „Zu erstatten“.';
                break;
            case 'ignore':
                $ok = swpa_pay_set_status($tx, 'ignored');
                $msg = 'Ignoriert.';
                break;
            case 'unignore':
                $ok = swpa_pay_set_status($tx, 'review');
                $msg = 'Wieder unter „Zu prüfen“.';
                break;
            case 'undo':
                $ok = swpa_pay_undo($tx);
                $msg = 'Zuordnung aufgehoben – die Buchung steht wieder unter „Zu prüfen“.';
                break;
            case 'refund_done':
            case 'refund_open':
                $ok = $t['refund_cents'] > 0 && swpa_pay_refund_done($tx, $do === 'refund_done');
                $msg = $do === 'refund_done' ? 'Als erstattet markiert.' : 'Erstattung wieder offen.';
                break;
        }
    }
    $tab = sanitize_key((string) ($_POST['tab'] ?? 'review'));
    wp_safe_redirect(add_query_arg($ok ? 'swpa_msg' : 'swpa_err', rawurlencode($ok ? $msg : 'Das ging nicht (Buchung geändert oder schon zugeordnet?).'),
        swpa_pay_url(['tab' => isset(SWPA_PAY_TABS[$tab]) ? $tab : 'review'])));
    exit;
});

add_action('admin_post_swpa_pay_assign', function () {
    swpa_admin_check();
    $tx = (int) ($_POST['tx'] ?? 0);
    check_admin_referer('swpa_pay_assign_' . $tx);
    $t = swpa_pay_tx($tx);
    $alloc = [];
    $err = '';
    foreach (array_map('intval', (array) ($_POST['regs'] ?? [])) as $rid) {
        $c = swpa_pay_parse_eur(wp_unslash((string) ($_POST['cents'][$rid] ?? '')));
        if ($c === null || $c <= 0) {
            $err = 'Bitte für jede markierte Anmeldung einen Betrag angeben.';
            break;
        }
        $alloc[] = [$rid, $c];
    }
    $sum = array_sum(array_column($alloc, 1));
    if (!$t) {
        $err = 'Buchung nicht gefunden.';
    } elseif (!$err && !$alloc) {
        $err = 'Bitte mindestens eine Anmeldung markieren.';
    } elseif (!$err && $sum > $t['amount_cents']) {
        $err = 'Die Beträge (' . SWPA_Pay_Matcher::eur($sum) . ') sind höher als die Zahlung (' . SWPA_Pay_Matcher::eur($t['amount_cents']) . ').';
    }
    if ($err === '' && !swpa_pay_apply($tx, $alloc, $t['amount_cents'] - $sum, 'manual')) {
        $err = 'Speichern ging nicht (schon zugeordnet?).';
    }
    if ($err !== '') {
        wp_safe_redirect(add_query_arg('swpa_err', rawurlencode($err), swpa_pay_url(['assign' => $tx])));
        exit;
    }
    $rest = $t['amount_cents'] - $sum;
    wp_safe_redirect(add_query_arg('swpa_msg', rawurlencode('Zugeordnet.' . ($rest > 0 ? ' Rest ' . SWPA_Pay_Matcher::eur($rest) . ' steht unter „Zu erstatten“.' : '')),
        swpa_pay_url(['tab' => 'assigned'])));
    exit;
});

/* ---------- import log, settings ---------- */

function swpa_pay_log_table(): void {
    global $wpdb;
    $rows = (array) $wpdb->get_results('SELECT * FROM ' . swpa_pay_table('import') . ' ORDER BY id DESC LIMIT 100', ARRAY_A);
    if (!$rows) {
        echo '<p>Noch nichts importiert.</p>';
        return;
    }
    echo '<table class="widefat striped"><thead><tr><th>Import</th><th>Datei</th><th>Datei erstellt</th><th>Zeitraum</th><th class="num">Gutschriften</th>'
        . '<th class="num">neu</th><th class="num">Duplikat</th><th class="num">automatisch</th><th class="num">zu prüfen</th><th class="num">nicht zuordenbar</th>'
        . '<th class="num">ohne Bezug</th><th class="num">Abbuchungen</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $u = get_userdata((int) $r['user_id']);
        echo '<tr><td>' . esc_html(wp_date('d.m.Y H:i', strtotime((string) $r['created']))) . ($u ? '<br><small>' . esc_html($u->display_name) . '</small>' : '') . '</td>'
            . '<td>' . esc_html($r['file_name']) . '</td><td>' . esc_html(swpa_pay_date(substr((string) $r['file_created'], 0, 10))) . '</td>'
            . '<td>' . esc_html(trim(swpa_pay_date((string) $r['period_from']) . ' – ' . swpa_pay_date((string) $r['period_to']), ' –')) . '</td>';
        foreach (['credits', 'new_tx', 'duplicates', 'auto', 'review', 'unmatched', 'skipped', 'debits'] as $k) {
            echo '<td class="num">' . (int) $r[$k] . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table>';
}

function swpa_pay_settings_form(): void {
    $s = swpa_pay_settings();
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-pay-settings">';
    wp_nonce_field('swpa_pay_settings');
    echo '<input type="hidden" name="action" value="swpa_pay_settings"><table class="form-table">'
        . '<tr><th>Alles manuell bestätigen</th><td><label><input type="checkbox" name="manual" value="1"' . checked($s['manual'], '1', false)
        . '> nichts automatisch zuordnen, auch sichere Treffer nur vorschlagen</label><p class="description">Sonst wird automatisch gebucht, wenn die '
        . 'Rechnungsnummer im Verwendungszweck steht, der Betrag genau stimmt und der Name passt (Nachname im Verwendungszweck, Auftraggeber*in = Person, '
        . 'Rechnungsname oder Verein, oder bekannte IBAN).</p></td></tr>'
        . '<tr><th><label for="swpa-pay-window">Zeitfenster „nur Betrag passt“</label></th><td><input id="swpa-pay-window" type="number" min="1" max="365" name="window_days" value="'
        . (int) $s['window_days'] . '" class="small-text"> Tage<p class="description">Ohne Rechnungsnummer und ohne passenden Namen wird nur vorgeschlagen, wenn genau eine offene '
        . 'Anmeldung über diesen Betrag in diesem Zeitraum vor der Zahlung angelegt wurde und der Verwendungszweck ein Stichwort enthält.</p></td></tr>'
        . '<tr><th><label for="swpa-pay-kw">Stichwörter</label></th><td><textarea id="swpa-pay-kw" name="keywords" rows="6" class="regular-text">' . esc_textarea((string) $s['keywords'])
        . '</textarea><p class="description">Ein Wort je Zeile. Eingänge mit einem Stichwort im Verwendungszweck werden gespeichert, auch wenn keine Anmeldung passt '
        . '(„Nicht zuordenbar“). Die Event-Kürzel (z.B. TDS) zählen immer. Keine Wörter eintragen, die auch in anderen Zahlungen an den Verein stehen '
        . '(z.B. Vereinsname, „Beitrag“) – sonst werden fremde Eingänge gespeichert.</p></td></tr>';
    do_action('swpa_pay_settings_fields', $s);
    echo '</table><p><button class="button button-primary">Speichern</button></p></form>';
}

add_action('admin_post_swpa_pay_settings', function () {
    swpa_admin_check();
    check_admin_referer('swpa_pay_settings');
    swpa_pay_settings_save($_POST);
    wp_safe_redirect(add_query_arg('swpa_msg', rawurlencode('Einstellungen gespeichert.'), swpa_pay_url(['tab' => 'settings'])));
    exit;
});

/* ---------- ticket page: bank payments of this registration ---------- */

function swpa_pay_reg_box(array $reg): void {
    $allocs = swpa_pay_reg_allocs((int) $reg['id']);
    $st = swpa_pay_state($reg);
    echo '<div class="swpa-pay-regbox"><strong>Zahlstatus:</strong> <span class="swpa-paystate swpa-paystate-' . esc_attr($st['key']) . '">' . esc_html($st['label']) . '</span>';
    if ($allocs) {
        echo '<ul>';
        foreach ($allocs as $a) {
            echo '<li>' . esc_html(swpa_pay_date((string) $a['booking_date'])) . ': ' . esc_html(SWPA_Pay_Matcher::eur((int) $a['amount_cents']))
                . ' von ' . esc_html((string) $a['name']) . ' <small>(' . ($a['kind'] === 'auto' ? 'automatisch' : 'bestätigt') . ')</small></li>';
        }
        echo '</ul>';
    } else {
        echo ' <small>– keine Bankzahlung zugeordnet.</small>';
    }
    if ($st['over'] > 0) {
        echo '<p>Überzahlung: ' . esc_html(SWPA_Pay_Matcher::eur($st['over'])) . '</p>';
    }
    if (!empty($st['due'])) {
        echo '<p>Zahlungsfrist: ' . esc_html(wp_date('d.m.Y', $st['due'])) . '</p>';
    }
    echo ' <a href="' . esc_url(swpa_pay_url()) . '">Zahlungsabgleich</a></div>';
}

/** Small note under the "paid" toggle in the overview (bank payments). */
function swpa_pay_list_note(array $r, int $alloc): string {
    $st = swpa_pay_state($r, $alloc);
    if ($st['key'] === 'overdue') {
        return '<span class="swpa-paynote swpa-overdue">' . esc_html($st['label']) . '</span>';
    }
    if ($alloc <= 0) {
        return '';
    }
    $t = match (true) {
        $st['key'] === 'partial' => 'teilweise, Rest ' . SWPA_Pay_Matcher::eur($st['rest']) . (!empty($st['overdue']) ? ', überfällig' : ''),
        $st['over'] > 0 => 'Bank, Überzahlung ' . SWPA_Pay_Matcher::eur($st['over']),
        default => 'per Bank',
    };
    return '<span class="swpa-paynote">' . esc_html($t) . '</span>';
}
