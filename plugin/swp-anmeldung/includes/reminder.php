<?php
/* Mail reminder to the club: registration data of an event must be deleted (daily WP-Cron check). */

defined('ABSPATH') || exit;

const SWPA_REMINDER_HOOK = 'swpa_purge_reminder';
/** Days before the deadline on which a reminder is sent; after the deadline weekly until the data is deleted. */
const SWPA_REMINDER_DAYS = [28, 7];

// on init, not on activation: plugin updates do not run the activation hook
add_action('init', function () {
    if (!wp_next_scheduled(SWPA_REMINDER_HOOK)) {
        wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'daily', SWPA_REMINDER_HOOK);
    }
});
add_action(SWPA_REMINDER_HOOK, fn() => swpa_purge_reminders_send());

/** Recipient: notification address of the settings, else the site admin. */
function swpa_purge_reminder_to(): string {
    $to = (string) swpa_settings()['notify'];
    return is_email($to) ? $to : (string) get_option('admin_email');
}

/** Reminder step at $now: '' = none yet, 'd28' / 'd7' = days before, 'o0', 'o1', ... = weeks after the deadline. */
function swpa_purge_reminder_step(int $due, int $now): string {
    if ($now >= $due) {
        return 'o' . intdiv($now - $due, WEEK_IN_SECONDS);
    }
    $step = '';
    foreach (SWPA_REMINDER_DAYS as $d) {
        if ($now >= $due - $d * DAY_IN_SECONDS) {
            $step = 'd' . $d;
        }
    }
    return $step;
}

/** Send the due reminders, each step once per event and deadline. Returns the number of mails sent. */
function swpa_purge_reminders_send(?int $now = null): int {
    $now ??= time();
    $sent = 0;
    foreach (swpa_event_list() as $cfg) {
        $due = swpa_event_purge_due_ts($cfg);
        $step = $due ? swpa_purge_reminder_step($due, $now) : '';
        if ($step === '' || !empty($cfg['purged'])) {
            continue;
        }
        $mark = $due . ':' . $step;   // a changed event date starts the reminders again
        $n = count(swpa_reg_ids($cfg['id']));
        if (!$n || get_post_meta($cfg['id'], '_swpa_purge_reminder', true) === $mark) {
            continue;
        }
        $date = wp_date('d.m.Y', $due);
        $late = $now >= $due;
        $subject = ($late ? 'Überfällig: ' : 'Erinnerung: ') . "Anmeldedaten löschen – {$cfg['title_de']} (Frist $date)";
        $body = "Hallo,\n\n"
            . ($late ? "die Speicherfrist für die Anmeldedaten von „{$cfg['title_de']}“ ist am $date abgelaufen. Bitte löscht die Daten jetzt.\n\n"
                     : "die Anmeldedaten von „{$cfg['title_de']}“ müssen laut unseren Datenschutzhinweisen bis zum $date gelöscht werden.\n\n")
            . "Gespeicherte Anmeldungen: $n\n\n"
            . "So geht es:\n"
            . "1. Falls noch nötig: CSV-Export sichern. Auch exportierte Dateien müssen fristgerecht gelöscht werden.\n"
            . "2. Im Event unter „Datenschutz: Anmeldedaten löschen“ auf „Anmeldedaten dieses Events jetzt löschen“ klicken:\n"
            . '   ' . admin_url('admin.php?page=swpa-events&edit=' . $cfg['id'] . '#swpa-purge') . "\n\n"
            . "Die Rechnungsangaben bleiben dabei erhalten. Gelöscht wird nichts automatisch.\n"
            . "Diese Erinnerung kommt nach Fristablauf wöchentlich, bis die Daten gelöscht sind.\n";
        if (wp_mail(swpa_purge_reminder_to(), $subject, $body, ['Content-Type: text/plain; charset=UTF-8'])) {
            update_post_meta($cfg['id'], '_swpa_purge_reminder', $mark);   // only when sent: otherwise retry the next day
            $sent++;
        }
    }
    return $sent;
}
