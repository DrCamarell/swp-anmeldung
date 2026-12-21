<?php
/*
 * MT940 bank statements (SWIFT customer statement, the "MT940/STA" export of German online banking) → the same
 * transactions as SWPA_Camt::parse(). Booked credits only (MT940 has no pending entries), EUR only. German banks put
 * the details into :86: with subfields (?20-?29/?60-?63 purpose with SEPA keywords EREF+/SVWZ+/ABWA+, ?31 IBAN, ?32/?33 name).
 * Bank references are not used for duplicate detection (in MT940 they are not unique everywhere), the hash is.
 */

defined('ABSPATH') || defined('SWPA_TESTING') || exit;

final class SWPA_Mt940 {
    private const SEPA = 'EREF|KREF|MREF|CRED|DEBT|COAM|OAMT|SVWZ|ABWA|ABWE|IBAN|BIC';
    private const LINE = 27;   // length of a purpose/name line in :86:, words are cut there

    /** Does the text look like an MT940 statement? */
    public static function looks(string $data): bool {
        $data = ltrim($data, "\xEF\xBB\xBF");
        return !str_contains($data, "\0") && preg_match('/^:20:/m', $data) && preg_match('/^:(25|60[FM]):/m', $data);
    }

    /** Parse an MT940 file. Returns ['tx' => [...], 'skipped' => [...], 'created', 'from', 'to']. */
    public static function parse(string $raw): array {
        $raw = ltrim($raw, "\xEF\xBB\xBF");
        if (!self::looks($raw)) {
            throw new SWPA_Camt_Exception('Keine MT940-Datei (Felder :20:, :25:, :60F: fehlen).');
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');   // most German banks export ISO-8859-1/Windows-1252
        }
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $raw = (string) preg_replace('/\{[1-3]:(?:[^{}]|\{[^{}]*\})*\}|\{4:|\{5:(?:[^{}]|\{[^{}]*\})*\}/', "\n", $raw);   // SWIFT header blocks
        $fields = [];
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^:(\d{2}[A-Z]?):(.*)$/', $line, $m)) {
                $fields[] = [$m[1], $m[2]];
            } elseif (trim($line) === '') {
                continue;
            } elseif (trim($line) === '-' || trim($line) === '-}') {
                $fields[] = ['-', ''];
            } elseif ($fields && end($fields)[0] !== '-') {
                $fields[array_key_last($fields)][1] .= "\n" . $line;
            }
        }
        $out = ['tx' => [], 'skipped' => ['debit' => 0, 'pending' => 0, 'currency' => 0], 'created' => '', 'from' => '', 'to' => ''];
        $account = '';
        $currency = 'EUR';
        $open = null;   // :61: waiting for its :86:
        $flush = function () use (&$open, &$out, &$account, &$currency) {
            if ($open === null) {
                return;
            }
            [$line, $info] = $open;
            $open = null;
            if ($line['mark'] !== 'C') {
                $out['skipped']['debit']++;   // debits and reversals (RC/RD) are no incoming payments
            } elseif ($currency !== 'EUR') {
                $out['skipped']['currency']++;
            } else {
                $out['tx'][] = self::tx($line, $info, $account);
            }
        };
        foreach ($fields as [$tag, $v]) {
            switch ($tag) {
                case '20':
                case '-':
                    $flush();
                    break;
                case '25':
                    $flush();
                    $a = strtoupper((string) preg_replace('/\s+/', '', $v));
                    $account = preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $a) ? $a : trim($v);
                    break;
                case '60F':
                case '60M':
                    $flush();
                    if (preg_match('/^[CD](\d{6})([A-Z]{3})/', trim($v), $m)) {
                        $currency = $m[2];
                        $d = self::date($m[1]);
                        $out['from'] = $out['from'] === '' ? $d : min($out['from'], $d);
                    }
                    break;
                case '62F':
                case '62M':
                    $flush();
                    if (preg_match('/^[CD](\d{6})/', trim($v), $m)) {
                        $out['to'] = max($out['to'], self::date($m[1]));
                    }
                    break;
                case '61':
                    $flush();
                    $open = [self::line($v), ''];
                    break;
                case '86':
                    if ($open !== null && $open[1] === '') {
                        $open[1] = $v;
                    }
                    break;
            }
        }
        $flush();
        return $out;
    }

    /** :61: statement line: value date, entry date, C/D/RC/RD, amount, type, references. */
    private static function line(string $v): array {
        $first = explode("\n", $v)[0];
        if (!preg_match('/^(\d{6})(\d{4})?(R?[CD])([A-Z])?(\d{1,12}),(\d{0,2})/', $first, $m)) {
            throw new SWPA_Camt_Exception('Umsatzzeile (:61:) nicht lesbar: „' . mb_substr($first, 0, 40) . '“');
        }
        $value = self::date($m[1]);
        $book = $value;
        if ($m[2] !== '') {
            $y = (int) substr($value, 0, 4);
            $vm = (int) substr($value, 5, 2);
            $bm = (int) substr($m[2], 0, 2);
            $y += $vm === 12 && $bm === 1 ? 1 : ($vm === 1 && $bm === 12 ? -1 : 0);
            $book = sprintf('%04d-%s-%s', $y, substr($m[2], 0, 2), substr($m[2], 2, 2));
        }
        return ['value' => $value, 'book' => $book, 'mark' => $m[3], 'cents' => (int) $m[5] * 100 + (int) str_pad($m[6], 2, '0')];
    }

    private static function date(string $yymmdd): string {
        return '20' . substr($yymmdd, 0, 2) . '-' . substr($yymmdd, 2, 2) . '-' . substr($yymmdd, 4, 2);
    }

    /**
     * Join wrapped lines. Pieces are [text, cut]: cut = the line was filled to the full length, so a word was split
     * there and the next piece follows without a space; otherwise one space.
     */
    private static function join(array $pieces): string {
        $s = '';
        $cut = false;
        foreach ($pieces as [$t, $c]) {
            $s .= ($s === '' || $cut ? '' : ' ') . $t;
            $cut = $c;
        }
        return trim($s);
    }

    private static function tx(array $line, string $info, string $account): array {
        $name = '';
        $iban = '';
        $lines = [];   // [raw text, full line?]
        $flat = str_replace("\n", '', $info);
        if (preg_match('/^\d{3}([^\w\s])/', $flat, $m)) {
            // structured: GVC code, then ?NN subfields (the separator is the 4th character, usually "?")
            $parts = preg_split('/' . preg_quote($m[1], '/') . '(\d{2})/', substr($flat, 3), -1, PREG_SPLIT_DELIM_CAPTURE);
            $nameParts = [];
            for ($i = 1; $i < count($parts); $i += 2) {
                $k = (int) $parts[$i];
                $raw = (string) ($parts[$i + 1] ?? '');
                $item = [rtrim($raw), mb_strlen(rtrim($raw)) >= self::LINE];
                if (($k >= 20 && $k <= 29) || ($k >= 60 && $k <= 63)) {
                    $lines[] = $item;
                } elseif ($k === 31) {
                    $iban = strtoupper(str_replace(' ', '', $raw));
                } elseif ($k === 32 || $k === 33) {
                    $nameParts[] = $item;
                }
            }
            $name = self::join($nameParts);
            if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban)) {
                $iban = '';   // old account number instead of an IBAN
            }
        } else {
            foreach (explode("\n", $info) as $l) {
                $lines[] = [trim($l), false];   // free text: lines are not cut inside words
            }
        }
        // SEPA keywords: EREF+/SVWZ+/ABWA+... start a new part (at the start of a line or after a space)
        $seg = ['' => []];
        $cur = '';
        foreach ($lines as [$l, $full]) {
            $pieces = preg_split('/(?:^|\s)(?=(?:' . self::SEPA . ')\+)/', $l);
            foreach ($pieces as $j => $piece) {
                $c = $full && $j === count($pieces) - 1;
                if (preg_match('/^(' . self::SEPA . ')\+(.*)$/s', $piece, $km)) {
                    $cur = $km[1];
                    $seg[$cur][] = [$km[2], $c];
                } elseif ($piece !== '') {
                    $seg[$cur][] = [$piece, $c];
                }
            }
        }
        $txt = fn(string $k) => isset($seg[$k]) ? self::join($seg[$k]) : '';
        $purpose = isset($seg['SVWZ']) ? $txt('SVWZ') : $txt('');
        $e2e = $txt('EREF');
        return [
            'booking_date' => $line['book'], 'value_date' => $line['value'], 'amount_cents' => $line['cents'], 'currency' => 'EUR',
            'name' => SWPA_Camt::clean($name, 140), 'name2' => SWPA_Camt::clean($txt('ABWA'), 140), 'iban' => $iban,
            'purpose' => SWPA_Camt::clean($purpose, 500), 'e2e' => SWPA_Camt::clean(strtoupper($e2e) === 'NOTPROVIDED' ? '' : $e2e, 64),
            'bank_ref' => '', 'account' => $account, 'note' => '',
        ];
    }
}
