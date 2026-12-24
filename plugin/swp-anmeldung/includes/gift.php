<?php
/* Gift tickets: switch per event, data in _swpa_data['gift'], who gets which mail, hint text of the ticket confirmation.
   The PDF itself is drawn in gift_pdf.php. A registration without the 'gift' entry behaves exactly as before. */

defined('ABSPATH') || exit;

const SWPA_GIFT_FROM_MAX = 80;
const SWPA_GIFT_MSG_MAX = 200;

const SWPA_GIFT_DESIGNS = [
    'urkunde' => ['Geschenkurkunde', 'Gift certificate'],   // first = default
    'brief'   => ['Briefkopf', 'Letterhead'],
];

/** Default hint on the ticket confirmation (approved by the PO); editable per event. {name} = giver, {weitergaben} = sentence about result transfers. */
const SWPA_GIFT_HINT_DE = 'Dieses Ticket ist ein Geschenk und auf deinen Namen gebucht. {name} hat bei der Anmeldung in deinem Auftrag unseren Teilnahmebedingungen, dem Verhaltenskodex und den Datenschutzhinweisen zugestimmt. {weitergaben} Beim Event wird fotografiert und gefilmt. Gezielte Aufnahmen von dir machen wir nur, wenn du uns das selbst erlaubst, zum Beispiel beim Check-in; auf Übersichtsaufnahmen kannst du trotzdem zu sehen sein. Bist du mit etwas nicht einverstanden oder stimmt eine Angabe nicht, schreib uns bitte vor dem Event an events@schildwache-potsdam.de.';
const SWPA_GIFT_HINT_EN = 'This ticket is a gift and is booked in your name. {name} accepted our terms of participation, the code of conduct and the privacy notice on your behalf when registering. {weitergaben} Photos and videos are taken at the event. We only take targeted pictures of you if you allow it yourself, for example at check-in; you may still appear in overview shots. If you do not agree with something or a detail is wrong, please write to us before the event at events@schildwache-potsdam.de.';

/** Gift data of a registration, null for a normal ticket. */
function swpa_gift(array $reg): ?array {
    $g = $reg['data']['gift'] ?? null;
    return is_array($g) ? $g : null;
}

/** Free text typed by strangers: plain text, no control characters, bounded length and (multi line) at most four lines. */
function swpa_gift_text($v, int $max, bool $multiline = false): string {
    $v = is_scalar($v) ? (string) $v : '';
    $v = $multiline ? sanitize_textarea_field($v) : sanitize_text_field($v);
    $v = str_replace('&lt;', '<', $v);   // a lone "<" (e.g. "<3") stays readable; real tags are already removed
    $v = trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $v));
    if ($multiline) {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $v)), fn($l) => $l !== ''));
        if (count($lines) > 4) {
            $lines = array_merge(array_slice($lines, 0, 3), [implode(' ', array_slice($lines, 3))]);
        }
        $v = implode("\n", $lines);
    }
    return trim(mb_substr($v, 0, $max));
}

/** Gift fields of the form ($in = request). The e-mail of the gifted person and the check-in flag only come from the backend. */
function swpa_gift_input(array $in, bool $backend = false): array {
    $design = is_string($in['gift_design'] ?? null) ? $in['gift_design'] : '';
    $g = [
        'from' => swpa_gift_text($in['gift_from'] ?? '', SWPA_GIFT_FROM_MAX),
        'msg' => swpa_gift_text($in['gift_msg'] ?? '', SWPA_GIFT_MSG_MAX, true),
        'design' => isset(SWPA_GIFT_DESIGNS[$design]) ? $design : array_key_first(SWPA_GIFT_DESIGNS),
        'email' => '', 'checked' => false, 'consent_by' => '', 'consent_at' => '',
    ];
    if ($backend) {
        $g['email'] = sanitize_email(is_scalar($in['gift_email'] ?? null) ? (string) $in['gift_email'] : '');
        $g['checked'] = !empty($in['gift_checked']);
    }
    return $g;
}

/** The photo/video consent: never taken from the giver (answered by the gifted person at check-in). */
function swpa_consent_is_photo(array $c): bool {
    if (($c['key'] ?? '') === 'photos') {
        return true;
    }
    return ($c['type'] ?? 'check') === 'yesno' && preg_match('/foto|photo|video/iu', ($c['de'] ?? '') . ' ' . ($c['en'] ?? '')) === 1;
}

function swpa_gift_recipient(array $reg): string {
    return trim(($reg['data']['first'] ?? '') . ' ' . ($reg['data']['last'] ?? ''));
}

/** Who to address in mails to the giver: the billing name (the payer), else "gift from", else nobody. */
function swpa_gift_giver(array $reg): string {
    $bill = trim((string) ($reg['data']['bill_name'] ?? ''));
    return $bill !== '' ? $bill : trim((string) (swpa_gift($reg)['from'] ?? ''));
}

/** E-mail of the participant for exports: for gifts only the one added in the backend, never the giver's. */
function swpa_reg_participant_email(array $reg): string {
    $g = swpa_gift($reg);
    return (string) ($g ? ($g['email'] ?? '') : ($reg['data']['email'] ?? ''));
}

/** Sentence about the result transfers that apply to the booked tournaments ('' if none). */
function swpa_gift_transfers(array $cfg, array $items, string $lang): string {
    $on = [];
    foreach ($cfg['consents'] ?? [] as $c) {
        $when = (string) ($c['when'] ?? '');
        if (($when === 'ddhf' || $when === 'liga') && swpa_consent_relevant($cfg, $c, $items)) {
            $on[$when] = true;
        }
    }
    if (!$on) {
        return '';
    }
    $to = [];
    if (isset($on['ddhf'])) {
        $to[] = swpa_t($lang, 'den DDHF', 'the DDHF');
        $to[] = 'HEMA Ratings';
    }
    if (isset($on['liga'])) {
        $to[] = swpa_t($lang, 'die TdS-Liga', 'the TdS league');
    }
    $last = array_pop($to);
    $list = $to ? implode(', ', $to) . swpa_t($lang, ' und ', ' and ') . $last : $last;
    return swpa_t($lang, "Deine Turnierergebnisse geben wir je nach Turnier an $list weiter.",
                         "Depending on the tournament we pass your tournament results on to $list.");
}

/** Editable hint text of the event in the given language (empty setting = default text). */
function swpa_gift_hint_template(array $cfg, string $lang): string {
    if ($lang === 'en') {
        return trim((string) ($cfg['gift_hint_en'] ?? '')) ?: SWPA_GIFT_HINT_EN;
    }
    return trim((string) ($cfg['gift_hint_de'] ?? '')) ?: SWPA_GIFT_HINT_DE;
}

/** Hint text as saved in the event editor: '' while it is the default text (so later improvements of the default apply). */
function swpa_gift_hint_clean($raw, string $default): string {
    $v = trim(str_replace("\r", '', sanitize_textarea_field(wp_unslash((string) (is_scalar($raw) ? $raw : '')))));
    return $v === $default ? '' : mb_substr($v, 0, 1500);
}

function swpa_gift_hint(array $cfg, array $reg): string {
    $l = $reg['lang'];
    $from = trim((string) (swpa_gift($reg)['from'] ?? ''));
    $text = strtr(swpa_gift_hint_template($cfg, $l), [
        '{name}' => $from !== '' ? $from : swpa_t($l, 'Die schenkende Person', 'The person giving you this ticket'),
        '{weitergaben}' => swpa_gift_transfers($cfg, (array) ($reg['data']['items'] ?? []), $l),
    ]);
    return trim((string) preg_replace('/[ \t]{2,}/', ' ', $text));   // no double space when a placeholder is empty
}

/* ---------- mails ---------- */

/** Does a mail text talk about money? Such mails never go to the gifted person. */
function swpa_mail_about_money(string $text): bool {
    return preg_match('/\{(betrag|positionen|rechnung|bankdaten|verwendungszweck|frist)\}|€|\bEUR\b|\bIBAN\b|rechnung|invoice|überweis/iu', $text) === 1;
}

/**
 * Recipient and final texts of a template mail about one registration: [to, subject, body].
 * Normal tickets: the registered address, placeholders replaced. Gifts: everything goes to the giver, with a clear note whose
 * ticket it is. Only if the gifted person's address was added and the mail is pure event information ($event_info, no money,
 * no invoice) it goes to the gifted person instead.
 */
function swpa_mail_render(string $subject, string $body, array $cfg, array $reg, bool $event_info): array {
    $g = swpa_gift($reg);
    if (!$g) {
        return [(string) ($reg['data']['email'] ?? ''), swpa_mail_placeholders($subject, $cfg, $reg), swpa_mail_placeholders($body, $cfg, $reg)];
    }
    $rcpt = (string) ($g['email'] ?? '');
    if ($event_info && is_email($rcpt) && !swpa_mail_about_money($subject . "\n" . $body)) {
        return [$rcpt, swpa_mail_placeholders($subject, $cfg, $reg, true), swpa_mail_placeholders($body, $cfg, $reg, true)];
    }
    $l = $reg['lang'];
    $name = swpa_gift_recipient($reg);
    $note = swpa_t($l, "Es geht um das Ticket für $name, das du verschenkst.", "This is about the ticket for $name, which you are giving as a gift.");
    $text = swpa_mail_placeholders($body, $cfg, $reg);
    // after the greeting line ("Hallo …,"), else on top
    $parts = explode("\n", $text, 2);
    $text = count($parts) === 2 && str_ends_with(rtrim($parts[0]), ',')
        ? $parts[0] . "\n\n" . $note . "\n\n" . ltrim($parts[1], "\n")
        : $note . "\n\n" . $text;
    return [(string) ($reg['data']['email'] ?? ''),
            swpa_mail_placeholders($subject, $cfg, $reg) . swpa_t($l, " (Geschenkticket für $name)", " (gift ticket for $name)"), $text];
}

/** Intro of the confirmation mail to the giver (replaces "thank you for registering"). */
function swpa_gift_mail_intro(array $cfg, array $reg): string {
    $l = $reg['lang'];
    $title = swpa_t($l, $cfg['title_de'], $cfg['title_en']);
    $giver = swpa_gift_giver($reg);
    $name = swpa_gift_recipient($reg);
    $first = (string) ($reg['data']['first'] ?? '');
    $hasInv = !empty($reg['invoice']);
    $later = (string) (swpa_gift($reg)['email'] ?? '') !== '';   // address of the gifted person added in the backend
    $de = 'Hallo' . ($giver !== '' ? " $giver" : '') . ",\n\ndanke, du verschenkst ein Ticket für $title an $name! "
        . ($hasInv ? "Im Anhang findest du zwei PDF-Dateien:\n- deine Rechnung\n- die Ticketbestätigung ohne Preis zum Ausdrucken oder Weiterleiten\n\n"
                   : "Im Anhang findest du die Ticketbestätigung zum Ausdrucken oder Weiterleiten.\n\n")
        . ($later ? '' : "$first bekommt von uns keine E-Mail. ")
        . "Bitte gib die Ticketbestätigung selbst weiter und sprich die Zustimmungen ab, die du im Auftrag von $first abgegeben hast.\n\nDie Angaben:\n\n";
    $en = 'Hi' . ($giver !== '' ? " $giver" : '') . ",\n\nthank you, you are giving $name a ticket for $title! "
        . ($hasInv ? "Attached you will find two PDF files:\n- your invoice\n- the ticket confirmation without price, to print or forward\n\n"
                   : "Attached you will find the ticket confirmation, to print or forward.\n\n")
        . ($later ? '' : "$first will not get an e-mail from us. ")
        . "Please pass the ticket confirmation on yourself and talk about the consents you gave on behalf of $first.\n\nThe details:\n\n";
    return swpa_t($l, $de, $en);
}

/* ---------- download links ---------- */

/** Signed link to exactly one document of a gift: 'invoice' or 'gift'. The token of one document never opens the other. */
function swpa_doc_token(string $doc, int $id): string {
    return hash_hmac('sha256', "swpa-dl-$doc|$id", wp_salt('auth'));
}

function swpa_doc_url(string $doc, int $id): string {
    return add_query_arg(['action' => 'swpa_download', 'doc' => $doc, 'id' => $id, 't' => swpa_doc_token($doc, $id)], admin_url('admin-post.php'));
}
