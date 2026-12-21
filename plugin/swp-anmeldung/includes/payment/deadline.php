<?php
/*
 * Payment deadlines (0.3.2): due date per registration, "überfällig" state, optional daily WP-Cron job for reminder mails
 * and cancellation of unpaid registrations (both off by default), anonymising old bank transactions without allocation.
 * Never cancels with a partial payment, for cash payers or test registrations.
 */

defined('ABSPATH') || exit;

const SWPA_PAY_CRON = 'swpa_pay_daily';
const SWPA_PAY_DEADLINE_DEFAULTS = [
    'due_before'       => 7,     // at the latest X days before the first event day (0 = only the event's payment term)
    'due_min'          => 3,     // but at least X days after the registration (late registrations)
    'remind'           => '0',   // daily: send the template "Zahlungserinnerung" once when overdue
    'cancel_after'     => 0,     // daily: cancel X days after the reminder if still nothing was paid (0 = never)
    'retention_days'   => 90,    // "nicht zuordenbar" / "ignoriert" older than X days ... (0 = keep)
    'retention_mode'   => 'anonymize',   // ... anonymise or delete
    'uninstall_delete' => '0',   // delete tables and settings of the payment matching when the plugin is deleted
];

function swpa_pay_dl_settings(): array {
    return array_replace(SWPA_PAY_DEADLINE_DEFAULTS, array_intersect_key(swpa_pay_settings(), SWPA_PAY_DEADLINE_DEFAULTS));
}

add_filter('swpa_pay_settings_save', function (array $s, array $in) {
    $int = fn($k, $max) => max(0, min($max, (int) ($in[$k] ?? 0)));
    $s['due_before'] = $int('due_before', 90);
    $s['due_min'] = $int('due_min', 30);
    $s['remind'] = empty($in['remind']) ? '0' : '1';
    $s['cancel_after'] = $int('cancel_after', 60);
    $s['retention_days'] = $int('retention_days', 3650);
    $s['retention_mode'] = ($in['retention_mode'] ?? '') === 'delete' ? 'delete' : 'anonymize';
    $s['uninstall_delete'] = empty($in['uninstall_delete']) ? '0' : '1';
    return $s;
}, 10, 2);

/* ---------- due date and state ---------- */

/** First event day: last day minus (number of days - 1); 0 if the event has no last day. */
function swpa_pay_event_start(array $cfg): int {
    if (empty($cfg['end'])) {
        return 0;
    }
    return swpa_local_ts($cfg['end'] . 'T00:00') - max(0, count((array) ($cfg['days'] ?? [])) - 1) * DAY_IN_SECONDS;
}

/**
 * Due date (end of that day) for bank transfers: registration + payment term of the event, at the latest X days before the
 * event, but at least Y days after the registration. null for cash, free and test registrations.
 */
function swpa_pay_due(array $reg, ?array $cfg = null): ?int {
    if (($reg['data']['payment'] ?? 'transfer') !== 'transfer' || (float) $reg['total'] <= 0 || !empty($reg['test'])) {
        return null;
    }
    $cfg = $cfg ?? swpa_event_cfg($reg['event']);
    if (!$cfg) {
        return null;
    }
    $s = swpa_pay_dl_settings();
    $created = swpa_local_ts((string) $reg['created']);
    $due = $created + (int) ($cfg['pay_days'] ?? 14) * DAY_IN_SECONDS;
    $start = swpa_pay_event_start($cfg);
    if ($start && (int) $s['due_before'] > 0) {
        $due = min($due, $start - (int) $s['due_before'] * DAY_IN_SECONDS);
    }
    $due = max($due, $created + (int) $s['due_min'] * DAY_IN_SECONDS);
    return swpa_local_ts(wp_date('Y-m-d', $due) . 'T23:59:59');
}

/** Payment state with due date: open → overdue; partial keeps its key and gets the flag. */
add_filter('swpa_pay_state', function (array $st, array $reg) {
    $st['due'] = null;
    $st['overdue'] = false;
    if (!in_array($st['key'], ['open', 'partial'], true)) {
        return $st;
    }
    $due = swpa_pay_due($reg);
    $st['due'] = $due;
    if ($due && time() > $due) {
        $st['overdue'] = true;
        if ($st['key'] === 'open') {
            $st['key'] = 'overdue';
            $st['label'] = 'überfällig seit ' . wp_date('d.m.Y', $due + 1);
        } else {
            $st['label'] .= ', überfällig';
        }
    }
    return $st;
}, 10, 2);

/* ---------- daily job ---------- */

add_action('init', function () {
    if (!wp_next_scheduled(SWPA_PAY_CRON)) {
        wp_schedule_event(time() + 10 * MINUTE_IN_SECONDS, 'daily', SWPA_PAY_CRON);
    }
});
add_action(SWPA_PAY_CRON, fn() => swpa_pay_daily_run());

/**
 * Reminders and cancellations (if switched on) and clean-up of old bank transactions without allocation.
 * Returns counts; the last run is kept in the option swpa_pay_last_run.
 */
function swpa_pay_daily_run(?int $now = null): array {
    $now = $now ?? time();
    $s = swpa_pay_dl_settings();
    $out = ['reminded' => 0, 'cancelled' => 0, 'cleaned' => 0, 'time' => $now];
    if ($s['remind'] === '1' || (int) $s['cancel_after'] > 0) {
        $sums = swpa_pay_alloc_sums();
        foreach (get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $id) {
            $r = swpa_reg_get((int) $id);
            if (!$r || $r['status'] !== 'registered' || $r['paid'] || ($sums[$id] ?? 0) > 0 || !empty($r['test'])) {
                continue;   // never with a (partial) payment
            }
            $due = swpa_pay_due($r);
            if (!$due || $now <= $due) {
                continue;
            }
            $reminded = (int) get_post_meta($id, '_swpa_pay_reminded', true);
            if ($s['remind'] === '1' && !$reminded) {
                if (swpa_mail_send_tpl((int) $id, 'reminder')) {
                    update_post_meta($id, '_swpa_pay_reminded', $now);
                    $out['reminded']++;
                }
            } elseif ((int) $s['cancel_after'] > 0 && $reminded && $now >= $reminded + (int) $s['cancel_after'] * DAY_IN_SECONDS) {
                update_post_meta($id, '_swpa_pay_cancelled_unpaid', $now);
                swpa_reg_cancel((int) $id);   // place is free again, mail "Ticket storniert"
                $out['cancelled']++;
            }
        }
    }
    $out['cleaned'] = swpa_pay_cleanup($now);
    update_option('swpa_pay_last_run', $out, false);
    return $out;
}

/** "nicht zuordenbar" and "ignoriert" older than X days: anonymise (name, IBAN, purpose removed) or delete. Allocated ones stay. */
function swpa_pay_cleanup(?int $now = null): int {
    global $wpdb;
    $s = swpa_pay_dl_settings();
    $days = (int) $s['retention_days'];
    if ($days <= 0) {
        return 0;
    }
    $t = swpa_pay_table('tx');
    $limit = wp_date('Y-m-d H:i:s', ($now ?? time()) - $days * DAY_IN_SECONDS);
    $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM $t WHERE status IN ('unmatched', 'ignored') AND anonymized IS NULL AND created < %s", $limit)));
    foreach ($ids as $id) {
        if (swpa_pay_tx_allocs($id)) {
            continue;
        }
        if ($s['retention_mode'] === 'delete') {
            $wpdb->delete($t, ['id' => $id]);
        } else {
            $wpdb->update($t, ['name' => '', 'name2' => '', 'iban' => '', 'purpose' => '', 'e2e' => '', 'proposal' => '{}',
                               'anonymized' => current_time('mysql'), 'updated' => current_time('mysql')], ['id' => $id]);
        }
    }
    return count($ids);
}

/* ---------- settings (tab "Einstellungen" of the Zahlungsabgleich) ---------- */

add_action('swpa_pay_settings_fields', function () {
    $s = swpa_pay_dl_settings();
    $last = get_option('swpa_pay_last_run');
    $num = fn($k, $max) => '<input type="number" min="0" max="' . $max . '" name="' . $k . '" value="' . (int) $s[$k] . '" class="small-text">';
    echo '<tr><th colspan="2"><h2>Zahlungsfrist</h2></th></tr>'
        . '<tr><th>Frist</th><td>Zahlungsfrist des Events (Event-Editor, z.B. 14 Tage) ab Anmeldung, aber spätestens ' . $num('due_before', 90)
        . ' Tage vor dem ersten Eventtag und mindestens ' . $num('due_min', 30) . ' Tage nach der Anmeldung.'
        . '<p class="description">Danach gilt eine offene Überweisung als „überfällig“ (Übersicht: Filter „überfällig“). Bar und Testanmeldungen nie. '
        . 'Erster Eventtag = „Letzter Eventtag“ minus Zahl der Tage.</p></td></tr>'
        . '<tr><th>Erinnerung</th><td><label><input type="checkbox" name="remind" value="1"' . checked($s['remind'], '1', false)
        . '> einmal automatisch die Vorlage „Zahlungserinnerung“ schicken, sobald eine Anmeldung überfällig ist (täglicher Lauf)</label>'
        . '<p class="description">Nicht bei Teilzahlungen, bar oder Testanmeldungen.</p></td></tr>'
        . '<tr><th>Stornieren</th><td>' . $num('cancel_after', 60) . ' Tage nach der Erinnerung automatisch stornieren, wenn bis dahin nichts eingegangen ist '
        . '(0 = nie)<p class="description">Nur zusammen mit der Erinnerung. Der Platz wird frei, die Vorlage „Ticket storniert“ geht raus. Nie bei einer Teilzahlung. '
        . 'Vorsicht: vorher Kontoauszug importieren, sonst trifft es Leute, deren Zahlung schon da ist.</p></td></tr>'
        . '<tr><th colspan="2"><h2>Datenschutz</h2></th></tr>'
        . '<tr><th>Aufräumen</th><td>Buchungen unter „Nicht zuordenbar“ und „Ignoriert“ nach ' . $num('retention_days', 3650) . ' Tagen '
        . '<select name="retention_mode"><option value="anonymize">anonymisieren (Datum und Betrag bleiben)</option><option value="delete"'
        . selected($s['retention_mode'], 'delete', false) . '>löschen</option></select> (0 = behalten)'
        . '<p class="description">Zugeordnete Buchungen bleiben (Aufbewahrungspflicht). Eingänge ohne Bezug werden gar nicht erst gespeichert.</p></td></tr>'
        . '<tr><th>Plugin löschen</th><td><label><input type="checkbox" name="uninstall_delete" value="1"' . checked($s['uninstall_delete'], '1', false)
        . '> beim Löschen des Plugins die Daten des Zahlungsabgleichs löschen (Buchungen, Zuordnungen, Importprotokoll, diese Einstellungen)</label>'
        . '<p class="description">Anmeldungen, Rechnungen und alle anderen Daten bleiben in jedem Fall erhalten.</p></td></tr>';
    if (is_array($last)) {
        echo '<tr><th>Letzter Lauf</th><td>' . esc_html(wp_date('d.m.Y H:i', (int) $last['time'])) . ': ' . (int) $last['reminded'] . ' Erinnerungen, '
            . (int) $last['cancelled'] . ' storniert, ' . (int) $last['cleaned'] . ' Buchungen aufgeräumt.</td></tr>';
    }
});
