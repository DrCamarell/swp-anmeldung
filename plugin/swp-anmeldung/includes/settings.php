<?php
/* Global settings (club as invoice issuer, bank, mail addresses). Stored in option swpa_settings. */

defined('ABSPATH') || exit;

const SWPA_SETTING_FIELDS = [
    'name'     => ['Rechnungssteller (Verein)', 'text'],
    'street'   => ['Straße', 'text'],
    'city'     => ['PLZ Ort', 'text'],
    'taxno'    => ['Steuernummer', 'text'],
    'tax_note' => ['Steuerhinweis auf der Rechnung (z.B. Befreiung/USt)', 'textarea'],
    'holder'   => ['Kontoinhaber', 'text'],
    'bank'     => ['Bank', 'text'],
    'iban'     => ['IBAN', 'text'],
    'bic'      => ['BIC', 'text'],
    'prefix'   => ['Präfix Rechnungsnummer (mit Event-Kürzel: SWP → SWP-TDS2027-001, ohne: SWP2027-0001)', 'text'],
    'email'    => ['Kontakt-E-Mail (Briefkopf, Spalte Postanschrift)', 'text'],
    'letter_lines' => ['Briefkopf: Zeilen unter dem Vereinsnamen (z.B. Untertitel, Website)', 'textarea'],
    'img_lettering' => ['Briefkopf: Schriftzug als Bild (ersetzt den Vereinsnamen; optional)', 'media'],
    'img_logo1' => ['Briefkopf: Logo 1 (oben rechts)', 'media'],
    'img_logo2' => ['Briefkopf: Logo 2 (ganz rechts; optional)', 'media'],
    'img_background' => ['Briefkopf: Hintergrundbild (schon blass, z.B. JPG; optional)', 'media'],
    'signer'   => ['Rechnung: Gruß-Unterschrift (je Zeile: Name, Funktion …; leer = Vereinsname)', 'textarea'],
    'footer_cols' => ['Fußzeile: weitere Spalten zwischen Postanschrift und Bank (Spalten durch eine Zeile -- trennen, erste Zeile = Name)', 'textarea'],
    'footer_line' => ['Fußzeile: Zeile darunter (z.B. Registereintrag)', 'text'],
    'img_footer' => ['Fußzeile: Logoleiste als ein Bild (volle Breite; optional)', 'media'],
    'notify'   => ['Benachrichtigung bei neuer Anmeldung und Erinnerung an die Löschfrist an', 'email'],
    'reply_to' => ['Antwortadresse für Teilnehmer-Mails', 'email'],
    'from_email' => ['Absenderadresse für Teilnehmer-Mails (Postfach der eigenen Domain, z.B. events@schildwache-potsdam.de; leer = WordPress-Standard)', 'email'],
    'from_name' => ['Absendername für Teilnehmer-Mails (leer = Rechnungssteller)', 'text'],
    'signature' => ['Gruß / Unterschrift unter allen Mails ({signatur})', 'text'],
    'paid_mail' => ['Zahlungsbestätigung automatisch senden, sobald „bezahlt“ gesetzt wird', 'checkbox'],
    'mail_paid_subject' => ['Zahlungsbestätigung: Betreff (Deutsch #### Englisch)', 'text'],
    'mail_paid_body'    => ['Zahlungsbestätigung: Text (Deutsch, dann eine Zeile ####, dann Englisch)', 'mailbody'],
    'mail_reminder_subject' => ['Zahlungserinnerung: Betreff (Deutsch #### Englisch)', 'text'],
    'mail_reminder_body'    => ['Zahlungserinnerung: Text (Deutsch, dann eine Zeile ####, dann Englisch)', 'mailbody'],
];

/** Placeholders usable in all mail texts (also shown in the backend). */
const SWPA_MAIL_HELP = '{vorname} {nachname} {event} {betrag} {rechnung} {positionen} {bankdaten} {verwendungszweck} {frist} {signatur}';

const SWPA_MAIL_DEFAULTS = [
    'mail_paid_subject' => 'Zahlung erhalten – {event} #### Payment received – {event}',
    'mail_paid_body' => "Hallo {vorname},\n\nwir haben deine Zahlung über {betrag} erhalten – damit ist deine Anmeldung zu {event} final. Gebucht hast du:\n\n{positionen}\n\nWeitere Infos schicken wir dir vor dem Event. Bei Fragen antworte einfach auf diese E-Mail.\n\nBis bald!\n\nViele Grüße\n{signatur}\n####\nHi {vorname},\n\nwe have received your payment of {betrag} – your registration for {event} is now final. You booked:\n\n{positionen}\n\nWe will send you further information before the event. If you have any questions, just reply to this e-mail.\n\nSee you soon!\n\nBest regards\n{signatur}",
    'mail_reminder_subject' => 'Zahlungserinnerung {event} ({rechnung}) #### Payment reminder {event} ({rechnung})',
    'mail_reminder_body' => "Hallo {vorname},\n\nwir hoffen, es geht dir gut! Dies ist eine freundliche Erinnerung: Deine Teilnahmegebühr für {event} ist bei uns noch nicht eingegangen. Bitte überweise sie innerhalb der nächsten 3 Werktage, um deinen Platz zu sichern.\n\nDeine Buchung:\n{positionen}\n\nZahlungsdaten:\n{bankdaten}\nVerwendungszweck: {verwendungszweck}\n\nKommt die Zahlung nicht rechtzeitig, geben wir deinen Platz bei Bedarf an andere frei. Wenn es Probleme gibt oder du mehr Zeit brauchst, melde dich bitte gleich bei uns. Falls du inzwischen bezahlt hast, ignoriere diese E-Mail bitte.\n\nViele Grüße\n{signatur}\n####\nHi {vorname},\n\nwe hope you are well! This is a friendly reminder that we have not yet received your participation fee for {event}. Please transfer it within the next 3 working days to secure your spot.\n\nYour booking:\n{positionen}\n\nPayment details:\n{bankdaten}\nReference: {verwendungszweck}\n\nIf we do not receive the payment in time, your spot may be released to other participants. If there are any issues or you need more time, please contact us right away. If you have paid in the meantime, please ignore this e-mail.\n\nBest regards\n{signatur}",
];

function swpa_settings(): array {
    $defaults = array_fill_keys(array_keys(SWPA_SETTING_FIELDS), '');
    $defaults['name'] = 'Schildwache Potsdam e.V.';
    $defaults['prefix'] = 'SWP';
    $defaults['notify'] = 'events@schildwache-potsdam.de';
    $defaults['holder'] = 'Schildwache Potsdam e.V.';
    $defaults['signature'] = 'Das Orga-Team';
    $defaults['paid_mail'] = '1';
    $defaults = array_replace($defaults, SWPA_MAIL_DEFAULTS);
    $s = get_option('swpa_settings', []);
    return array_replace($defaults, is_array($s) ? $s : []);
}

function swpa_settings_save(array $raw): void {
    $s = [];
    foreach (SWPA_SETTING_FIELDS as $k => [$label, $type]) {
        $v = wp_unslash((string) ($raw[$k] ?? ''));
        $s[$k] = match ($type) {
            'email'    => sanitize_email($v),
            'textarea' => sanitize_textarea_field($v),
            'mailbody' => sanitize_textarea_field($v),
            'checkbox' => $v !== '' ? '1' : '0',
            'media'    => (string) absint($v),
            default    => sanitize_text_field($v),
        };
    }
    $s['prefix'] = preg_replace('/[^A-Z0-9]/', '', strtoupper($s['prefix'])) ?: 'SWP';
    update_option('swpa_settings', $s, false);
}

/** Local file of an image setting (attachment id) if it is a PNG/JPEG FPDF can embed, else ''. */
function swpa_settings_image(array $s, string $key): string {
    $id = (int) ($s[$key] ?? 0);
    $f = $id ? (string) get_attached_file($id) : '';
    return $f !== '' && is_readable($f) && preg_match('/\.(png|jpe?g)$/i', $f) ? $f : '';
}

/** Headers for mails to participants: plain text, From (own domain, less spam) and Reply-To from the settings. */
function swpa_mail_headers(): array {
    $set = swpa_settings();
    $h = ['Content-Type: text/plain; charset=UTF-8'];
    if (is_email($set['from_email'])) {
        $name = trim(str_replace(['"', "\r", "\n", '<', '>'], '', (string) ($set['from_name'] !== '' ? $set['from_name'] : $set['name'])));
        $h[] = 'From: ' . ($name !== '' ? "\"$name\" " : '') . '<' . $set['from_email'] . '>';
    }
    if (is_email($set['reply_to'])) {
        $h[] = 'Reply-To: ' . $set['reply_to'];
    }
    return $h;
}
