<?php
/*
 * EPC QR code ("GiroCode") payload after EPC069-12 version 002: SEPA credit transfer with recipient, IBAN, amount and an
 * unstructured remittance text. Pure PHP without WordPress.
 */

defined('ABSPATH') || defined('SWPA_TESTING') || exit;

final class SWPA_Epc {
    /** IBAN without spaces in capitals, '' if the format or the check digits are wrong. */
    public static function iban(string $iban): string {
        $iban = strtoupper((string) preg_replace('/\s+/', '', $iban));
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return '';
        }
        $num = '';
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $ch) {
            $num .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }
        $rest = 0;
        foreach (str_split($num, 7) as $part) {
            $rest = (int) ($rest . $part) % 97;
        }
        return $rest === 1 ? $iban : '';
    }

    /** BIC in capitals, '' if empty or invalid (the BIC is optional in version 002). */
    public static function bic(string $bic): string {
        $bic = strtoupper((string) preg_replace('/\s+/', '', $bic));
        return preg_match('/^[A-Z]{6}[A-Z2-9][A-NP-Z0-9]([A-Z0-9]{3})?$/', $bic) ? $bic : '';
    }

    /** One line of text: no line breaks/control characters, trimmed, at most $max characters. */
    public static function line(string $s, int $max): string {
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
        $s = (string) preg_replace('/\s{2,}/u', ' ', $s);
        return mb_substr($s, 0, $max, 'UTF-8');
    }

    /** "EUR12.30" from cents. */
    public static function amount(int $cents): string {
        return sprintf('EUR%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    /**
     * Payload for a transfer of $cents to $name/$iban with $text as unstructured remittance information.
     * Returns '' when it cannot be built (no valid IBAN, no name, amount out of range).
     */
    public static function payload(string $name, string $iban, string $bic, int $cents, string $text): string {
        $iban = self::iban($iban);
        $name = self::line($name, 70);
        if ($iban === '' || $name === '' || $cents < 1 || $cents > 99999999999) {
            return '';
        }
        $lines = ['BCD', '002', '1', 'SCT', self::bic($bic), $name, $iban, self::amount($cents), '', '', self::line($text, 140)];
        $out = implode("\n", $lines);
        return strlen($out) <= SWPA_QR::MAX_BYTES ? $out : '';
    }
}
