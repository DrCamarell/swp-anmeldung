<?php
/* Small helpers shared by all parts of the plugin. */

defined('ABSPATH') || defined('SWPA_TESTING') || exit;

/** Capability for everything in the backend (registrations contain personal data). Given to administrators on activation. */
const SWPA_CAP = 'swpa_manage';

/** Item groups an event can offer. */
const SWPA_GROUPS = [
    'tournament' => ['Turnier', 'Tournament'],
    'workshop'   => ['Workshop', 'Workshop'],
    'buffet'     => ['Buffet', 'Buffet'],
    'rental'     => ['Leihwaffe', 'Loaner weapon'],
    'other'      => ['Sonstiges', 'Other'],
];

/** What a discount code can cover besides the ticket (item groups + shirts), each switched on per code. */
const SWPA_CODE_EXTRAS = [
    'buffet' => 'Buffet/Essen',
    'rental' => 'Leihwaffe',
    'other'  => 'Sonstiges',
    'shirts' => 'Shirts',
];

/**
 * Extras a discount code covers. Older codes store a plain flag "auch Extras" (true = buffet, rental, other; never shirts).
 * $disc: a code of the event or the discount stored with a registration (null = no code).
 */
function swpa_code_extras(?array $disc): array {
    $x = $disc['extras'] ?? false;
    if (is_array($x)) {
        return array_values(array_intersect(array_keys(SWPA_CODE_EXTRAS), array_map('strval', $x)));
    }
    return !empty($x) ? ['buffet', 'rental', 'other'] : [];
}

const SWPA_PAYMENTS = [
    'transfer' => ['Überweisung (Rechnung per E-Mail)', 'Bank transfer (invoice by e-mail)'],
    'cash'     => ['Bar vor Ort', 'Cash on site'],
];

/** Ticket types. Only 'participant' can be booked in the public form; the others are created in the backend and are free unless a price is set. */
const SWPA_TYPES = [
    'participant' => 'Teilnehmer*in',
    'instructor'  => 'Instruktor*in',
    'orga'        => 'Orga',
    'helper'      => 'Helfer*in / Kampfrichter*in',
];

const SWPA_STATUS = [
    'registered' => 'angemeldet',
    'cancelled'  => 'storniert',
];

function swpa_lang($lang): string {
    return $lang === 'en' ? 'en' : 'de';
}

/** Pick the German or English variant. */
function swpa_t(string $lang, string $de, string $en): string {
    return $lang === 'en' && $en !== '' ? $en : $de;
}

function swpa_money(float $v, string $lang = 'de'): string {
    return $lang === 'en' ? '€' . number_format($v, 2, '.', ',') : number_format($v, 2, ',', '.') . ' €';
}

/** Local date-time string "YYYY-MM-DDTHH:MM" (site time zone) -> timestamp, 0 if empty/invalid. */
function swpa_local_ts(string $s): int {
    if ($s === '') {
        return 0;
    }
    $d = date_create_immutable($s, wp_timezone());
    return $d ? $d->getTimestamp() : 0;
}

function swpa_key(): string {
    return substr(bin2hex(random_bytes(6)), 0, 8);
}

/** Client IP key for rate limiting (hashed, nothing personal is stored). */
function swpa_ip_key(): string {
    return substr(hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), wp_salt('nonce')), 0, 16);
}
