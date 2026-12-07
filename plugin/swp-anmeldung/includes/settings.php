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
    'prefix'   => ['Präfix Rechnungsnummer (+ Jahr, z.B. SWP → SWP2027-0001)', 'text'],
    'notify'   => ['Benachrichtigung bei neuer Anmeldung an', 'email'],
    'reply_to' => ['Antwortadresse für Teilnehmer-Mails', 'email'],
];

function swpa_settings(): array {
    $defaults = array_fill_keys(array_keys(SWPA_SETTING_FIELDS), '');
    $defaults['name'] = 'Schildwache Potsdam e.V.';
    $defaults['prefix'] = 'SWP';
    $defaults['notify'] = 'events@schildwache-potsdam.de';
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
            default    => sanitize_text_field($v),
        };
    }
    $s['prefix'] = preg_replace('/[^A-Z0-9]/', '', strtoupper($s['prefix'])) ?: 'SWP';
    update_option('swpa_settings', $s, false);
}
