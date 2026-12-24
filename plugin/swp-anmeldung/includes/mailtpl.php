<?php
/* Mail templates: automatic mails (paid, ticket changed, cancelled) and mails sent on click (reminder, info, own ones).
   Stored in option swpa_mail_tpl (overrides of the built-in ones + own templates). Subject/body: "German #### English". */

defined('ABSPATH') || exit;

const SWPA_MAIL_TRIGGERS = [
    'paid'      => 'wenn „bezahlt“ gesetzt wird',
    'changed'   => 'wenn ein Ticket geändert wird (Positionen, Shirts, Betrag, Zahlungsart)',
    'cancelled' => 'wenn ein Ticket storniert wird',
];

/** Placeholders with explanation (legend in the template editor). */
const SWPA_MAIL_PLACEHOLDER_LEGEND = [
    '{vorname}' => 'Vorname der Person (bei Geschenktickets: Name der schenkenden Person)',
    '{nachname}' => 'Nachname (bei Geschenktickets an die schenkende Person leer)',
    '{event}' => 'Titel des Events (in der Sprache der Person)',
    '{betrag}' => 'Gesamtbetrag des Tickets, z.B. 40,00 €',
    '{positionen}' => 'Liste aller gebuchten Positionen mit Preisen, inkl. Summe',
    '{rechnung}' => 'Rechnungsnummer',
    '{verwendungszweck}' => 'Verwendungszweck für die Überweisung (Rechnungsnummer + Nachname)',
    '{bankdaten}' => 'Kontoinhaber, IBAN, BIC, Bank (aus den Einstellungen)',
    '{frist}' => 'Zahlungsfrist in Tagen (aus dem Event)',
    '{signatur}' => 'Gruß/Unterschrift (aus den Einstellungen)',
];

function swpa_mail_tpl_builtin(): array {
        return [
        'paid' => ['name' => 'Zahlungsbestätigung', 'trigger' => 'paid', 'enabled' => true, 'attach' => true,
            'subject' => 'Geldeingangs- und Anmeldebestätigung – {event} #### Payment and registration confirmation – {event}',
            'body' => "Hallo {vorname},\n\nwir bestätigen den Erhalt deiner Zahlung über {betrag}. Hiermit ist deine Anmeldung zu {event} finalisiert. Gebucht hast du:\n\n{positionen}\n\nFalls du dich noch nicht zum Mittagsbuffet entschieden hast, gib uns bitte schnellstmöglich Bescheid. Das Buffet kann auch vor Ort bezahlt werden. Weitere finale Informationen schicken wir dir vor dem Event. Bei Fragen melde dich bitte einfach bei uns.\n\nBis bald!\n\nMit freundlichen Grüßen\nAnna, Stephan & das Orga-Team\n####\nHi {vorname},\n\nwe are pleased to confirm the receipt of your payment of {betrag}. Your registration for {event} is hereby finalised. You booked:\n\n{positionen}\n\nIf you have not yet decided on the lunch buffet, please let us know as soon as possible. The buffet can also be paid for in cash on site. We will send you further final information before the event. If you have any questions, please feel free to contact us.\n\nSee you soon!\n\nBest regards\nAnna, Stephan & the organising team"],
        'changed' => ['name' => 'Ticket geändert', 'trigger' => 'changed', 'enabled' => true, 'attach' => true,
            'subject' => 'Dein Ticket wurde geändert – {event} #### Your ticket has been changed – {event}',
            'body' => "Hallo {vorname},\n\nwir haben dein Ticket für {event} angepasst. Aktuell gebucht:\n\n{positionen}\n\nDie aktuelle Rechnung hängt an. Wenn etwas nicht stimmt, antworte einfach auf diese E-Mail.\n\nViele Grüße\n{signatur}\n####\nHi {vorname},\n\nwe have changed your ticket for {event}. Currently booked:\n\n{positionen}\n\nThe current invoice is attached. If anything is wrong, just reply to this e-mail.\n\nBest regards\n{signatur}"],
        'cancelled' => ['name' => 'Ticket storniert', 'trigger' => 'cancelled', 'enabled' => true, 'attach' => false,
            'subject' => 'Deine Anmeldung wurde storniert – {event} #### Your registration has been cancelled – {event}',
            'body' => "Hallo {vorname},\n\ndeine Anmeldung zu {event} wurde storniert. Falls das nicht abgesprochen war oder du Fragen zur Erstattung hast, antworte einfach auf diese E-Mail.\n\nViele Grüße\n{signatur}\n####\nHi {vorname},\n\nyour registration for {event} has been cancelled. If this was not agreed or you have questions about a refund, just reply to this e-mail.\n\nBest regards\n{signatur}"],
        'reminder' => ['name' => 'Zahlungserinnerung', 'trigger' => '', 'enabled' => true, 'attach' => true,
            'subject' => 'Zahlungserinnerung – {event} ({rechnung}) #### Payment reminder – {event} ({rechnung})',
            'body' => "Hallo {vorname},\n\nwir hoffen, diese Nachricht erreicht dich wohlbehalten. Dies ist eine freundliche Erinnerung, dass wir deine Teilnahmegebühr für {event} noch nicht erhalten haben. Bitte stelle sicher, dass die Zahlung innerhalb der nächsten 3 Werktage auf unser Bankkonto überwiesen wird, um deinen Platz zu sichern.\n\nZahlungsdetails:\n{bankdaten}\n\nAls Verwendungszweck schreibe bitte: {verwendungszweck}\n\nDeine Buchung:\n{positionen}\n\nBitte überweise den Gesamtbetrag von {betrag}. Falls sich deine Planung geändert hat und der Betrag nicht mehr stimmt, melde dich bitte kurz bei uns.\n\nSollten wir die Zahlung nicht innerhalb der Frist erhalten, wird dein Platz bei Bedarf für andere Teilnehmende freigegeben. Falls es Probleme gibt oder du mehr Zeit benötigst, zögere bitte nicht, uns sofort zu kontaktieren. Falls du inzwischen bezahlt hast, ignoriere diese E-Mail bitte.\n\nVielen Dank für deine Kooperation.\n\nMit freundlichen Grüßen\nAnna, Stephan & das Orga-Team\n####\nHi {vorname},\n\nwe hope this message finds you well. This is a friendly reminder that we have not yet received your participation fee for {event}. Please make sure the payment is transferred to our bank account within the next 3 working days to secure your spot.\n\nPayment details:\n{bankdaten}\n\nAs the transfer reference, please write: {verwendungszweck}\n\nYour booking:\n{positionen}\n\nPlease transfer the total amount of {betrag}. If your plans have changed and the amount is no longer correct, please let us know.\n\nIf we do not receive your payment within the specified time, your spot may be released to other participants. If you encounter any issues or need more time, please do not hesitate to contact us immediately. If you have paid in the meantime, please ignore this e-mail.\n\nThank you for your cooperation.\n\nBest regards\nAnna, Stephan & the organising team"],
        'info' => ['name' => 'Info-Mail', 'trigger' => '', 'enabled' => true, 'attach' => false,
                   'subject' => 'Infos zu {event} #### Information about {event}',
                   'body' => "Hallo {vorname},\n\n…\n\nViele Grüße\n{signatur}\n####\nHi {vorname},\n\n…\n\nBest regards\n{signatur}"],
    ];
}

/** One-time: take over the texts that were edited in the settings before templates existed. */
function swpa_mail_tpl_migrate(): void {
    if (get_option('swpa_mail_tpl_migrated')) {
        return;
    }
    $old = get_option('swpa_settings', []);
    $tpl = get_option('swpa_mail_tpl', []);
    $tpl = is_array($tpl) ? $tpl : [];
    $map = ['paid' => ['mail_paid_subject', 'mail_paid_body'], 'reminder' => ['mail_reminder_subject', 'mail_reminder_body']];
    foreach ($map as $key => [$s, $b]) {
        if (is_array($old) && isset($old[$s], $old[$b]) && ($old[$s] !== SWPA_MAIL_DEFAULTS[$s] || $old[$b] !== SWPA_MAIL_DEFAULTS[$b])) {
            $tpl[$key] = ['subject' => (string) $old[$s], 'body' => (string) $old[$b]] + ($tpl[$key] ?? []);
        }
    }
    if (is_array($old) && ($old['paid_mail'] ?? '1') === '0') {
        $tpl['paid']['enabled'] = false;
    }
    update_option('swpa_mail_tpl', $tpl, false);
    update_option('swpa_mail_tpl_migrated', 1, true);
}

/** All templates: key => [name, trigger ('' = on click), enabled, attach, subject, body, builtin]. Built-in ones first. */
function swpa_mail_templates(): array {
    swpa_mail_tpl_migrate();
    $stored = get_option('swpa_mail_tpl', []);
    $stored = is_array($stored) ? $stored : [];
    $out = [];
    foreach (swpa_mail_tpl_builtin() as $k => $b) {
        $o = (array) ($stored[$k] ?? []);
        $out[$k] = ['builtin' => true, 'trigger' => $b['trigger'], 'name' => $b['name'],
                    'enabled' => array_key_exists('enabled', $o) ? (bool) $o['enabled'] : $b['enabled'],
                    'attach' => array_key_exists('attach', $o) ? (bool) $o['attach'] : $b['attach'],
                    'subject' => (string) (($o['subject'] ?? '') !== '' ? $o['subject'] : $b['subject']),
                    'body' => (string) (($o['body'] ?? '') !== '' ? $o['body'] : $b['body'])];
    }
    foreach ($stored as $k => $o) {
        if (!isset($out[$k]) && is_array($o) && preg_match('/^c_[a-z0-9]{4,12}$/', (string) $k)) {
            $out[$k] = ['builtin' => false, 'trigger' => '', 'name' => (string) ($o['name'] ?? $k), 'enabled' => true, 'attach' => !empty($o['attach']),
                        'subject' => (string) ($o['subject'] ?? ''), 'body' => (string) ($o['body'] ?? '')];
        }
    }
    return $out;
}

function swpa_mail_tpl_save(string $key, array $in): string {
    $all = get_option('swpa_mail_tpl', []);
    $all = is_array($all) ? $all : [];
    $builtin = swpa_mail_tpl_builtin();
    if ($key === '' || !isset($builtin[$key]) && !isset($all[$key])) {
        $key = 'c_' . substr(strtolower(wp_generate_password(8, false)), 0, 8);
    }
    $row = ['subject' => sanitize_text_field(wp_unslash((string) ($in['subject'] ?? ''))),
            'body' => sanitize_textarea_field(wp_unslash((string) ($in['body'] ?? ''))),
            'attach' => !empty($in['attach'])];
    if (isset($builtin[$key])) {
        $row['enabled'] = !empty($in['enabled']) || $builtin[$key]['trigger'] === '';
    } else {
        $row['name'] = sanitize_text_field(wp_unslash((string) ($in['name'] ?? ''))) ?: 'Neue Vorlage';
    }
    $all[$key] = $row;
    update_option('swpa_mail_tpl', $all, false);
    return $key;
}

function swpa_mail_tpl_delete(string $key, bool $reset_only = false): void {
    $all = get_option('swpa_mail_tpl', []);
    $all = is_array($all) ? $all : [];
    $builtin = swpa_mail_tpl_builtin();
    if (isset($builtin[$key]) || !$reset_only) {
        unset($all[$key]);
        update_option('swpa_mail_tpl', $all, false);
    }
}

/** Send a template to one registration ($to overrides the recipient, e.g. test mail). */
function swpa_mail_send_tpl(int $id, string $key, ?string $to = null): bool {
    $tpl = swpa_mail_templates()[$key] ?? null;
    $reg = swpa_reg_get($id);
    $cfg = $reg ? swpa_event_cfg($reg['event']) : null;
    if (!$tpl || !$cfg) {
        return false;
    }
    if (!$reg['invoice']) {   // nothing to pay: no invoice, so the built-in text must not announce one
        $tpl['body'] = str_replace(['Die aktuelle Rechnung hängt an. ', 'The current invoice is attached. '], '', $tpl['body']);
    }
    // gifts: automatic mails (payment, booking) always go to the giver, event information to the gifted person if known
    [$rcpt, $subject, $body] = swpa_mail_render($tpl['subject'], $tpl['body'], $cfg, $reg, $tpl['trigger'] === '' && !$tpl['attach']);
    $test = $to !== null;
    $to = $to ?? $rcpt;
    if (!is_email($to)) {
        return false;
    }
    $files = [];
    if ($tpl['attach'] && $reg['invoice']) {
        $files[] = swpa_invoice_pdf_file($id);
    }
    if ($tpl['trigger'] === 'changed' && swpa_gift($reg)) {
        $files[] = swpa_gift_pdf_file($id);   // the confirmation to pass on changed with the booking
    }
    $ok = wp_mail($to, ($reg['test'] ? '[TEST] ' : '') . $subject, $body, swpa_mail_headers(), array_filter($files));
    foreach (array_filter($files) as $file) {
        @unlink($file);
        @rmdir(dirname($file));
    }
    if ($ok && (!$test || $to === $rcpt)) {
        swpa_reg_log_mail($id, $subject);
    }
    return $ok;
}

/** Automatic mail for an event (paid, changed, cancelled): sends the enabled template with that trigger. */
function swpa_mail_auto(int $id, string $trigger): bool {
    foreach (swpa_mail_templates() as $key => $tpl) {
        if ($tpl['trigger'] === $trigger && $tpl['enabled']) {
            return swpa_mail_send_tpl($id, $key);
        }
    }
    return false;
}

/** Fingerprint of what a participant sees booked (to detect "ticket changed"). */
function swpa_reg_signature(array $reg): string {
    $items = (array) ($reg['data']['items'] ?? []);
    sort($items);
    return md5(wp_json_encode([$items, $reg['data']['shirts'] ?? [], $reg['data']['payment'] ?? '', round((float) $reg['total'], 2), $reg['data']['discount']['code'] ?? '']));
}

/* ---------- backend page ---------- */

add_action('admin_post_swpa_mailtpl_save', function () {
    swpa_admin_check();
    check_admin_referer('swpa_mailtpl');
    $key = sanitize_key((string) ($_POST['key'] ?? ''));
    if (isset($_POST['reset']) || isset($_POST['delete'])) {
        swpa_mail_tpl_delete($key, isset($_POST['reset']));
        wp_safe_redirect(swpa_admin_url('swpa-mailtpl', ['swpa_msg' => isset($_POST['reset']) ? 'Auf Standard zurückgesetzt.' : 'Vorlage gelöscht.']));
        exit;
    }
    $key = swpa_mail_tpl_save($key, $_POST);
    $msg = 'Gespeichert.';
    if (isset($_POST['testmail'])) {
        $me = wp_get_current_user();
        $ids = [];
        foreach (swpa_admin_events_all() as $cfg) {
            if ($ids = swpa_reg_ids($cfg['id'])) {
                break;
            }
        }
        $msg .= $ids && swpa_mail_send_tpl((int) end($ids), $key, $me->user_email)
            ? ' Testmail mit den Daten einer vorhandenen Anmeldung an ' . $me->user_email . ' gesendet.' : ' Testmail nicht gesendet (keine Anmeldung vorhanden?).';
    }
    wp_safe_redirect(swpa_admin_url('swpa-mailtpl', ['edit' => $key, 'swpa_msg' => $msg]));
    exit;
});

function swpa_admin_events_all(): array {
    $out = [];
    foreach (get_posts(['post_type' => 'swpa_event', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids']) as $id) {
        if ($c = swpa_event_cfg((int) $id)) {
            $out[] = $c;
        }
    }
    return $out;
}

function swpa_admin_mailtpl_page(): void {
    swpa_admin_check();
    $tpls = swpa_mail_templates();
    $edit = sanitize_key((string) ($_GET['edit'] ?? ''));
    echo '<div class="wrap swpa-admin"><h1>Mail-Vorlagen</h1>';
    swpa_admin_notice();
    $set = swpa_settings();
    echo '<p class="description">Absender aller Mails: <code>' . esc_html(is_email($set['from_email']) ? $set['from_email'] : 'WordPress-Standard') . '</code> (änderbar unter Einstellungen). '
        . 'Text auf Deutsch, dann eine Zeile <code>####</code>, dann Englisch – jede Person bekommt ihre Sprache. Platzhalter: ' . esc_html(SWPA_MAIL_HELP) . '</p>';
    if ($edit !== 'new' && !isset($tpls[$edit])) {
        echo '<table class="widefat striped" style="max-width:1000px"><thead><tr><th>Vorlage</th><th>Art</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($tpls as $k => $t) {
            $kind = $t['trigger'] !== '' ? 'automatisch, ' . SWPA_MAIL_TRIGGERS[$t['trigger']] : ($t['builtin'] ? 'auf Klick (E-Mails → Vorlage wählen)' : 'eigene, auf Klick');
            $state = $t['trigger'] === '' ? '–' : ($t['enabled'] ? '<strong style="color:#1a7f37">an</strong>' : '<span style="color:#b32d2e">aus</span>');
            echo '<tr><td><strong>' . esc_html($t['name']) . '</strong></td><td>' . esc_html($kind) . '</td><td>' . $state . '</td><td>'
                . '<a class="button" href="' . esc_url(swpa_admin_url('swpa-mailtpl', ['edit' => $k])) . '">Bearbeiten</a> '
                . ($t['trigger'] === '' ? '<a class="button" href="' . esc_url(swpa_admin_url('swpa-mail', ['preset' => $k])) . '">Verschicken …</a>' : '') . '</td></tr>';
        }
        echo '</tbody></table><p><a class="button button-primary" href="' . esc_url(swpa_admin_url('swpa-mailtpl', ['edit' => 'new'])) . '">+ Neue Vorlage</a></p>'
            . '<p class="description">Die Bestätigung direkt nach der Anmeldung (mit PDF) ist fest eingebaut und steht hier nicht zur Auswahl.</p></div>';
        return;
    }
    $isNew = $edit === 'new';
    $t = $isNew ? ['builtin' => false, 'trigger' => '', 'name' => '', 'enabled' => true, 'attach' => false, 'subject' => '', 'body' => ''] : $tpls[$edit];
    echo '<p><a href="' . esc_url(swpa_admin_url('swpa-mailtpl')) . '">← Alle Vorlagen</a></p><h2>' . esc_html($isNew ? 'Neue Vorlage' : $t['name']) . '</h2>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="swpa-mail">';
    wp_nonce_field('swpa_mailtpl');
    echo '<input type="hidden" name="action" value="swpa_mailtpl_save"><input type="hidden" name="key" value="' . esc_attr($isNew ? '' : $edit) . '">';
    if (!$t['builtin']) {
        echo '<label><span>Name (nur für dich)</span><input type="text" name="name" value="' . esc_attr($t['name']) . '" required></label>';
    }
    if ($t['trigger'] !== '') {
        echo '<label class="swpa-inline"><input type="checkbox" name="enabled" value="1"' . checked($t['enabled'], true, false) . '> Automatisch senden, ' . esc_html(SWPA_MAIL_TRIGGERS[$t['trigger']]) . '</label>';
    }
    echo '<label><span>Betreff (Deutsch #### Englisch)</span><input type="text" name="subject" value="' . esc_attr($t['subject']) . '" required></label>'
        . '<label><span>Text (Deutsch, dann eine Zeile ####, dann Englisch)</span><textarea name="body" rows="16" required>' . esc_textarea($t['body']) . '</textarea></label>'
        . '<label class="swpa-inline"><input type="checkbox" name="attach" value="1"' . checked($t['attach'], true, false) . '> Rechnung als PDF anhängen (wenn vorhanden)</label>'
        . swpa_mail_placeholder_legend()
        . '<p><button class="button button-primary">Speichern</button> <button class="button" name="testmail" value="1">Speichern und Testmail an mich</button> ';
    if ($t['builtin']) {
        echo '<button class="button" name="reset" value="1" onclick="return confirm(\'Auf den Standardtext zurücksetzen?\')">Standard wiederherstellen</button>';
    } elseif (!$isNew) {
        echo '<button class="button" name="delete" value="1" onclick="return confirm(\'Vorlage löschen?\')">Löschen</button>';
    }
    echo '</p></form></div>';
}

/** Legend of the placeholders; a click inserts one at the cursor of the focused subject/text field. */
function swpa_mail_placeholder_legend(): string {
    $o = '<div class="swpa-legend" style="background:#fff;border:1px solid #c3c4c7;padding:.6em 1em;margin:.8em 0;max-width:900px"><strong>Platzhalter</strong> '
        . '<span class="description">– anklicken fügt ihn an der Cursorposition in Betreff oder Text ein. Sie werden beim Senden durch die Daten der Person ersetzt. '
        . 'Deutsch und Englisch trennt eine Zeile <code>####</code>; jede Person bekommt ihre Sprache.</span><table class="widefat striped" style="margin-top:.5em"><tbody>';
    foreach (SWPA_MAIL_PLACEHOLDER_LEGEND as $k => $d) {
        $o .= '<tr><td style="width:12em"><button type="button" class="button button-small swpa-ph" data-ph="' . esc_attr($k) . '"><code>' . esc_html($k) . '</code></button></td><td>' . esc_html($d) . '</td></tr>';
    }
    $o .= '<tr><td><button type="button" class="button button-small swpa-ph" data-ph="' . esc_attr("\n####\n") . '"><code>####</code></button></td><td>Trennzeile zwischen deutschem und englischem Text</td></tr>';
    return $o . '</tbody></table></div><script>(function(){var last=null;document.querySelectorAll(\'form.swpa-mail input[name=subject],form.swpa-mail textarea[name=body]\').forEach(function(el){el.addEventListener(\'focus\',function(){last=el;});});'
        . 'document.querySelectorAll(\'.swpa-ph\').forEach(function(b){b.addEventListener(\'click\',function(){var el=last||document.querySelector(\'textarea[name=body]\');if(!el)return;var s=el.selectionStart||0,e=el.selectionEnd||0,t=b.dataset.ph;'
        . 'if(el.tagName===\'INPUT\'&&t.indexOf(\'\\n\')>=0)t=\' #### \';el.value=el.value.slice(0,s)+t+el.value.slice(e);el.focus();el.selectionStart=el.selectionEnd=s+t.length;});});})();</script>';
}
