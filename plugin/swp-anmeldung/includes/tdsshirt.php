<?php
/* TdS event shirt (Bella+Canvas 3001 unisex, navy): choice of fencer pair, slogan and name. Module: assets/tds-shirt/ (browser).
   Here: server-side check, texts and the sizes. No Printful, no print files – CamarellArts builds those from the CSV export. */

defined('ABSPATH') || exit;

const SWPA_TDS_SIZES = ['XS', 'S', 'M', 'L', 'XL', '2XL'];
const SWPA_TDS_NAME_MAX = 24;
const SWPA_TDS_SLOGANS = [
    1 => 'You seem a decent fellow, I hate to be doubled by you!',
    2 => 'You seem a decent fellow, I hate to beat you...',
    3 => 'Hello, my name is {name}. You defeated my coach. Prepare to be doubled.',
];

/** Is the TdS module the shirt type of this event? */
function swpa_shirt_is_tds(array $cfg): bool {
    return swpa_shirt_cfg($cfg)['module'] === 'tds';
}

/**
 * Check and normalise a TdS shirt choice (same rules as the browser module).
 * Returns [normalised ['fechter','spruch','name'], error text ('' = ok)].
 */
function swpa_tds_check(array $in, string $lang = 'de'): array {
    $t = fn($de, $en) => swpa_t($lang, $de, $en);
    $sc = fn($k) => is_scalar($in[$k] ?? null) ? (string) $in[$k] : '';
    $f = (int) $sc('fechter');
    $s = (int) $sc('spruch');
    $name = trim((string) preg_replace('/\s+/u', ' ', $sc('name')));
    $v = ['fechter' => $f, 'spruch' => $s, 'name' => ''];
    if (!in_array($f, [1, 2], true) || !in_array($s, [1, 2, 3], true)) {
        return [$v, $t('Bitte für jedes Shirt Fechter und Spruch wählen.', 'Please choose fencers and slogan for every shirt.')];
    }
    if ($s !== 3) {
        return [$v, ''];
    }
    $v['name'] = $name;
    if ($name === '') {
        return [$v, $t('Bitte einen Namen für den Spruch eingeben.', 'Please enter a name for the slogan.')];
    }
    if (mb_strlen($name) > SWPA_TDS_NAME_MAX) {
        return [$v, $t('Der Name auf dem Shirt darf höchstens ' . SWPA_TDS_NAME_MAX . ' Zeichen haben.', 'The name on the shirt may have at most ' . SWPA_TDS_NAME_MAX . ' characters.')];
    }
    if (!preg_match("/^[A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{017F}0-9 .,'\-&]+$/u", $name)) {
        return [$v, $t("Der Name auf dem Shirt darf nur Buchstaben, Ziffern, Leerzeichen und . , ' - & enthalten.", "The name on the shirt may only contain letters, digits, spaces and . , ' - &.")];
    }
    return [$v, ''];
}

/** Slogan text with the name filled in ("…" if there is none yet). */
function swpa_tds_slogan(int $s, string $name = ''): string {
    return str_replace('{name}', $name !== '' ? $name : '…', SWPA_TDS_SLOGANS[$s] ?? '');
}

/** Short code like the module's: F1-S3. */
function swpa_tds_code(array $sh): string {
    return 'F' . (int) ($sh['fechter'] ?? 1) . '-S' . (int) ($sh['spruch'] ?? 3);
}

/** Text for invoice, mails and lists: "Fechter 1 · Spruch 3 („Hello, my name is Jörg. …“)". */
function swpa_tds_describe(array $sh, string $lang): string {
    $s = (int) ($sh['spruch'] ?? 3);
    return swpa_t($lang, 'Fechter ', 'Fencers ') . (int) ($sh['fechter'] ?? 1) . ', ' . swpa_t($lang, 'Spruch ', 'slogan ') . $s
        . ' (' . swpa_t($lang, '„', '“') . swpa_tds_slogan($s, (string) ($sh['name'] ?? '')) . swpa_t($lang, '“', '”') . ')';
}
