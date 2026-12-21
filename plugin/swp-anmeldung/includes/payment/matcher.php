<?php
/*
 * Matching of incoming payments to registrations. Pure PHP without WordPress: gets the registrations as arrays and returns
 * for each credit a proposal (allocations in cents, reason, confidence, status). The reference is the existing invoice
 * number ("SWP-TDS2027-001", old series "SWP2027-0001", replaced numbers from the invoice history). There is no check digit,
 * so an automatic booking additionally needs the name check (last name in the purpose, payer = person/billing name/club,
 * or an IBAN known from earlier payments of this person).
 *
 * Registration array: id, numbers (current first, then replaced ones), old_numbers (replaced only), first, last, bill_name,
 * club, total_cents, alloc_cents (sum of bank allocations), paid (flag set by hand or by the matching), status
 * (registered|cancelled), payment (transfer|cash), created (Y-m-d H:i:s), ibans (known payer IBANs), label (for texts).
 */

defined('ABSPATH') || defined('SWPA_TESTING') || exit;

final class SWPA_Pay_Matcher {
    private const SEP = '[\s\-\.\/_#:,]*';
    private const MAX_GROUP = 5;
    private const MAX_CANDIDATES = 20;
    private const DAY = 86400;

    private array $regs = [];
    /** series key => ['re' => regex, 'pad' => int, 'seq' => [int => reg id], 'year' => string, 'test' => bool] */
    private array $series = [];
    private array $opts;

    /**
     * $opts: manual (bool, nothing automatic), window_days (amount-only proposals: registration at most this many days
     * before the booking), keywords (upper-case words that show a payment belongs to an event, e.g. TDS, TORNEO).
     */
    public function __construct(array $regs, array $opts = []) {
        $this->opts = $opts + ['manual' => false, 'window_days' => 30, 'keywords' => []];
        foreach ($regs as $r) {
            $this->addReg($r);
        }
    }

    /* ---------- registrations ---------- */

    private function addReg(array $r): void {
        $r += ['numbers' => [], 'old_numbers' => [], 'first' => '', 'last' => '', 'bill_name' => '', 'club' => '', 'alloc_cents' => 0,
               'paid' => false, 'status' => 'registered', 'payment' => 'transfer', 'created' => '', 'ibans' => [], 'label' => ''];
        $r['total_cents'] = (int) $r['total_cents'];
        $r['alloc_cents'] = (int) $r['alloc_cents'];
        $r['last_t'] = array_values(array_filter(self::tokens($r['last']), fn($t) => strlen($t) >= 3));
        $r['first_t'] = array_values(array_filter(self::tokens($r['first']), fn($t) => strlen($t) >= 2));
        $r['bill_t'] = self::tokens($r['bill_name']);
        $r['club_k'] = self::clubKey($r['club']);
        $r['ibans'] = array_map(fn($i) => strtoupper((string) preg_replace('/\s+/', '', $i)), $r['ibans']);
        if ($r['label'] === '') {
            $r['label'] = trim(($r['numbers'][0] ?? '#' . $r['id']) . ' ' . $r['first'] . ' ' . $r['last']);
        }
        $this->regs[$r['id']] = $r;
        foreach (array_unique(array_merge($r['numbers'], $r['old_numbers'])) as $n) {
            $this->addNumber((string) $n, (int) $r['id'], in_array($n, $r['old_numbers'], true) && !in_array($n, $r['numbers'], true));
        }
    }

    /** Register an invoice number: "SWP-TDS2027-001" (prefix-abbr+year-seq), "SWP2027-0001", both optionally with "TEST-". */
    private function addNumber(string $num, int $id, bool $old): void {
        $num = strtoupper(trim($num));
        if (preg_match('/^(TEST-)?([A-Z0-9]+)-([A-Z0-9]+)(\d{4})-(\d+)$/', $num, $m)) {
            [, $test, $prefix, $abbr, $year, $seq] = $m;
        } elseif (preg_match('/^(TEST-)?([A-Z0-9]*?[A-Z])(\d{4})-(\d+)$/', $num, $m)) {
            [, $test, $prefix, $year, $seq] = $m;
            $abbr = '';
        } else {
            return;
        }
        $key = "$test|$prefix|$abbr|$year";
        if (!isset($this->series[$key])) {
            $d = fn(string $s) => implode('', array_map(fn($c) => ['0' => '[0O]', '1' => '[1IL]'][$c] ?? $c, str_split($s)));
            $sep = self::SEP;
            $testPart = $test !== '' ? "TEST$sep" : '';
            $yearRe = '(?:' . $d(substr($year, 0, 2)) . ')?' . $d(substr($year, 2));
            $re = $abbr !== ''
                // abbreviation form: prefix optional ("TDS2027-001" is enough), 2-digit year allowed
                ? "/(?<![A-Z0-9])$testPart(?:" . preg_quote($prefix, '/') . "$sep)?" . preg_quote($abbr, '/') . "$sep$yearRe$sep([0-9OIL]{1,5})(?![0-9])/"
                : "/(?<![A-Z0-9])$testPart" . preg_quote($prefix, '/') . "$sep$yearRe$sep([0-9OIL]{1,5})(?![0-9])/";
            $this->series[$key] = ['re' => $re, 'pad' => strlen($seq), 'seq' => [], 'year' => $year, 'test' => $test !== '', 'abbr' => $abbr];
        }
        $this->series[$key]['seq'][(int) $seq] = [$id, $old];
    }

    /** Update after an allocation was stored (so later payments in the same import see it). */
    public function applied(int $regId, int $cents, bool $paid): void {
        if (isset($this->regs[$regId])) {
            $this->regs[$regId]['alloc_cents'] += $cents;
            $this->regs[$regId]['paid'] = $this->regs[$regId]['paid'] || $paid;
        }
    }

    public function reg(int $id): ?array {
        return $this->regs[$id] ?? null;
    }

    /** Amount still open in cents (0: paid by hand/flag, cancelled or fully allocated). */
    public static function open(array $r): int {
        if ($r['status'] === 'cancelled' || $r['paid']) {
            return 0;
        }
        return max(0, $r['total_cents'] - $r['alloc_cents']);
    }

    /* ---------- text helpers ---------- */

    /** Upper case ASCII with umlauts transliterated; other characters kept (separators matter for the number patterns). */
    public static function upper(string $s): string {
        $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ß' => 'ss', 'ẞ' => 'SS']);
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            $s = $t !== false ? $t : $s;
        }
        return strtoupper((string) preg_replace('/[^\x20-\x7E]/', ' ', $s));
    }

    /** Word tokens (letters only, upper case): "Müller-Schmidt, Anna" -> MUELLER, SCHMIDT, ANNA. */
    public static function tokens(string $s): array {
        return array_values(array_unique(array_filter(preg_split('/[^A-Z]+/', self::upper($s)), fn($t) => $t !== '')));
    }

    /** Club name without legal form and filler words, for comparison: "Fechtclub Musterstadt e.V." -> FECHTCLUBMUSTERSTADT. */
    public static function clubKey(string $s): string {
        $t = array_diff(self::tokens($s), ['E', 'V', 'EV', 'EINGETRAGENER', 'VEREIN', 'DER', 'DIE', 'DAS', 'UND', 'FUER', 'VON', 'ZU', 'ZUR', 'ZUM', 'IN', 'AM', 'AN', 'CLUB', 'SV', 'TSV', 'GMBH', 'UG']);
        return implode('', $t);
    }

    /** Damerau-Levenshtein distance (optimal string alignment): typo or two swapped neighbours = 1. */
    public static function distance(string $a, string $b): int {
        $la = strlen($a);
        $lb = strlen($b);
        $d = [];
        for ($i = 0; $i <= $la; $i++) {
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $lb; $j++) {
            $d[0][$j] = $j;
        }
        for ($i = 1; $i <= $la; $i++) {
            for ($j = 1; $j <= $lb; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }
        return $d[$la][$lb];
    }

    /* ---------- references ---------- */

    /**
     * Invoice numbers in the text (after normalising O->0, I/L->1 in the number). Returns [hits, near]:
     * hits = [reg id => ['raw' => matched text, 'old' => replaced number?]],
     * near = [reg id => matched text] for open registrations whose number differs by one digit or two swapped digits.
     */
    public function findRefs(string $text): array {
        $up = self::upper($text);
        $hits = [];
        $near = [];
        foreach ($this->series as $s) {
            if (!preg_match_all($s['re'], $up, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($mm as $m) {
                [$raw, $pos] = $m[0];
                if (!$s['test'] && preg_match('/TEST' . self::SEP . '$/', substr($up, max(0, $pos - 6), min(6, $pos)))) {
                    continue;   // "TEST-..." belongs to the test series
                }
                $digits = strtr($m[1][0], ['O' => '0', 'I' => '1', 'L' => '1']);
                $variants = [$digits];
                if (preg_match('/^(\d+)[OIL]+$/', $m[1][0], $v)) {
                    // letters right after the number: part of the next word ("001LUKAS") if a letter follows the match
                    $next = $up[$pos + strlen($raw)] ?? '';
                    $variants = ctype_alpha($next) ? [$v[1], $digits] : [$digits, $v[1]];
                }
                $found = false;
                foreach ($variants as $seq) {
                    if (isset($s['seq'][(int) $seq])) {
                        [$id, $old] = $s['seq'][(int) $seq];
                        $hits[$id] = ['raw' => $hits[$id]['raw'] ?? $raw, 'old' => ($hits[$id]['old'] ?? true) && $old];   // old only if every mention is old
                        $found = true;
                        break;
                    }
                }
                $want = str_pad($found ? $seq : $variants[0], $s['pad'], '0', STR_PAD_LEFT);
                foreach ($s['seq'] as $n => [$id, $old]) {
                    $have = str_pad((string) $n, $s['pad'], '0', STR_PAD_LEFT);
                    if (!$old && self::open($this->regs[$id]) > 0 && self::distance($want, $have) === 1) {
                        $near[$id] = $raw;
                    }
                }
            }
        }
        // number without abbreviation/prefix ("2027-001") or with a typo in the year: compare year+number digits
        if (!$hits && !$near && preg_match_all('/(?<![0-9])(20\d{2})' . self::SEP . '(\d{3,4})(?![0-9])/', $up, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                foreach ($this->series as $s) {
                    foreach ($s['seq'] as $n => [$id, $old]) {
                        if ($s['test'] || $old || self::open($this->regs[$id]) <= 0) {
                            continue;
                        }
                        $want = $m[1] . str_pad($m[2], $s['pad'], '0', STR_PAD_LEFT);
                        $have = $s['year'] . str_pad((string) $n, $s['pad'], '0', STR_PAD_LEFT);
                        if (self::distance($want, $have) <= 1) {
                            $near[$id] = $m[0];
                        }
                    }
                }
            }
        }
        return [$hits, array_diff_key($near, $hits)];
    }

    /** Does the payment fit the person? Returns how ('' = not). */
    public function nameCheck(array $r, array $tx): string {
        $payer = self::tokens($tx['name'] . ' ' . ($tx['name2'] ?? ''));
        $purpose = self::tokens(($tx['purpose'] ?? '') . ' ' . ($tx['e2e'] ?? ''));
        if ($r['last_t'] && array_intersect($r['last_t'], $purpose)) {
            return 'Nachname im Verwendungszweck';
        }
        if ($r['last_t'] && array_intersect($r['last_t'], $payer) && (!$r['first_t'] || array_intersect($r['first_t'], $payer))) {
            return 'Name der Person = Auftraggeber*in';
        }
        if (count($r['bill_t']) >= 2 && !array_diff($r['bill_t'], $payer)) {
            return 'Rechnungsname = Auftraggeber*in';
        }
        if ($this->clubMatch($r['club_k'], $tx)) {
            return 'Verein = Auftraggeber*in';
        }
        if (($tx['iban'] ?? '') !== '' && in_array(strtoupper($tx['iban']), $r['ibans'], true)) {
            return 'IBAN aus früherer Zahlung bekannt';
        }
        return '';
    }

    private function clubMatch(string $club, array $tx): bool {
        if (strlen($club) < 4) {
            return false;
        }
        foreach ([$tx['name'] ?? '', $tx['name2'] ?? ''] as $n) {
            $p = self::clubKey($n);
            if ($p === '') {
                continue;
            }
            if ($p === $club || (strlen($club) >= 6 && (str_contains($p, $club) || (strlen($p) >= 6 && str_contains($club, $p))))) {
                return true;
            }
            similar_text($p, $club, $pct);
            if ($pct >= 85) {
                return true;
            }
        }
        return false;
    }

    /** Weaker relation for payments without a reference: last name of the person as payer (first name not needed). */
    private function payerRelation(array $r, array $tx): string {
        $how = $this->nameCheck($r, $tx);
        if ($how !== '') {
            return $how;
        }
        $payer = self::tokens($tx['name'] . ' ' . ($tx['name2'] ?? ''));
        return $r['last_t'] && array_intersect($r['last_t'], $payer) ? 'Nachname = Auftraggeber*in' : '';
    }

    public function keywordHit(array $tx): bool {
        $up = self::upper(($tx['purpose'] ?? '') . ' ' . ($tx['e2e'] ?? ''));
        $tok = self::tokens($up);
        foreach ($this->opts['keywords'] as $k) {
            $k = self::upper((string) $k);
            if ($k !== '' && (in_array($k, $tok, true) || (strlen($k) >= 5 && str_contains(str_replace(' ', '', $up), str_replace(' ', '', $k))))) {
                return true;
            }
        }
        return false;
    }

    /* ---------- matching ---------- */

    /**
     * Proposal for one credit. Returns:
     *   status: auto | review | unmatched | skip (no relation at all: not stored)
     *   confidence: high | medium | low | ''
     *   alloc: [[reg id, cents], ...]   refund_cents: overpayment / money for a cancelled registration
     *   reason: text,  notes: [texts]
     */
    public function match(array $tx): array {
        $tx += ['name' => '', 'name2' => '', 'iban' => '', 'purpose' => '', 'e2e' => '', 'booking_date' => ''];
        $amount = (int) $tx['amount_cents'];
        [$hits, $near] = $this->findRefs($tx['purpose'] . ' ' . $tx['e2e']);
        $notes = [];
        if ($hits) {
            // a number whose person and amount do not fit, while a near number fits: probably a typo -> proposal for the near one
            foreach ($hits as $id => $h) {
                if ($this->nameCheck($this->regs[$id], $tx) !== '' || self::open($this->regs[$id]) === $amount) {
                    continue;
                }
                foreach ($near as $fid => $fraw) {
                    if ($this->nameCheck($this->regs[$fid], $tx) !== '') {
                        unset($hits[$id]);
                        $hits[$fid] = ['raw' => $fraw, 'old' => false];
                        $notes[] = "Rechnungsnummer „{$h['raw']}“ gehört zu {$this->regs[$id]['label']}; Name passt zu {$this->regs[$fid]['label']} (Tippfehler?).";
                        return $this->decide($tx, array_keys($hits), 'Rechnungsnummer mit Tippfehler', false, 'medium', $notes);
                    }
                }
            }
            $old = false;
            foreach ($hits as $id => $h) {
                if ($h['old']) {
                    $old = true;
                    $notes[] = "„{$h['raw']}“ ist eine alte (ersetzte) Rechnungsnummer von {$this->regs[$id]['label']}.";
                }
            }
            return $this->decide($tx, array_keys($hits), count($hits) > 1 ? 'Mehrere Rechnungsnummern im Verwendungszweck' : 'Rechnungsnummer im Verwendungszweck',
                !$old, $old ? 'medium' : 'high', $notes);
        }
        if ($near) {
            if (count($near) > 1) {
                // several near numbers: keep those whose person fits, if any
                $fit = array_filter(array_keys($near), fn($id) => $this->nameCheck($this->regs[$id], $tx) !== '');
                if ($fit) {
                    $near = array_intersect_key($near, array_flip($fit));
                }
            }
            foreach ($near as $id => $raw) {
                $notes[] = "„{$raw}“ ähnelt der Rechnungsnummer von {$this->regs[$id]['label']} (eine Ziffer anders, vertauscht oder ohne Kürzel).";
            }
            if (count($near) === 1) {
                return $this->decide($tx, array_keys($near), 'Rechnungsnummer mit Tippfehler', false, 'medium', $notes);
            }
            return $this->result('review', 'low', [], 0, 'Mehrere ähnliche Rechnungsnummern – bitte von Hand zuordnen', $notes, array_keys($near));
        }

        // B/C: no reference - payer, club, known IBAN, last name in the purpose (never test registrations without their number)
        $cand = [];
        foreach ($this->regs as $id => $r) {
            if ($r['status'] === 'cancelled' || self::open($r) <= 0 || !empty($r['test'])) {
                continue;
            }
            $how = $this->payerRelation($r, $tx);
            if ($how !== '') {
                $cand[$id] = $how;
            }
        }
        if ($cand) {
            $exact = array_keys(array_filter($cand, fn($how, $id) => self::open($this->regs[$id]) === $amount, ARRAY_FILTER_USE_BOTH));
            if (count($exact) === 1) {
                $id = $exact[0];
                return $this->result('review', $cand[$id] === 'Nachname = Auftraggeber*in' ? 'low' : 'medium', [[$id, $amount]], 0,
                    'Ohne Rechnungsnummer: ' . $cand[$id] . ', Betrag passt', $notes);
            }
            $group = $this->subsetSum(array_slice(array_keys($cand), 0, self::MAX_CANDIDATES), $amount);
            if ($group) {
                [$ids, $ambiguous] = $group;
                if ($ambiguous) {
                    $notes[] = 'Es gibt mehrere Kombinationen mit diesem Betrag.';
                }
                return $this->result('review', $ambiguous ? 'low' : 'medium', array_map(fn($id) => [$id, self::open($this->regs[$id])], $ids), 0,
                    'Sammelzahlung ohne Rechnungsnummer: ' . count($ids) . ' offene Anmeldungen (' . implode(', ', array_unique(array_map(fn($id) => $cand[$id], $ids))) . ') ergeben genau den Betrag', $notes);
            }
            if (count($cand) === 1) {
                $id = array_key_first($cand);
                return $this->decide($tx, [$id], 'Ohne Rechnungsnummer: ' . $cand[$id] . ', Betrag weicht ab', false, 'low', $notes);
            }
            return $this->result('review', 'low', [], 0, 'Ohne Rechnungsnummer, mehrere mögliche Anmeldungen – bitte von Hand zuordnen', $notes, array_keys($cand));
        }
        // amount only: one open registration with exactly this amount in the time window, and the purpose mentions the event
        $kw = $this->keywordHit($tx);
        if ($kw) {
            $same = [];
            $book = strtotime($tx['booking_date'] ?: 'now');
            foreach ($this->regs as $id => $r) {
                $created = strtotime((string) $r['created']) ?: 0;
                if (self::open($r) === $amount && $r['payment'] === 'transfer' && empty($r['test']) && $created <= $book + self::DAY
                    && $book - $created <= (int) $this->opts['window_days'] * self::DAY) {
                    $same[] = $id;
                }
            }
            if (count($same) === 1) {
                return $this->result('review', 'low', [[$same[0], $amount]], 0,
                    'Nur der Betrag passt (einzige offene Anmeldung über diesen Betrag in den letzten ' . (int) $this->opts['window_days'] . ' Tagen)', $notes);
            }
            return $this->result('unmatched', '', [], 0, 'Verwendungszweck nennt das Event, aber keine Anmeldung passt eindeutig', $notes);
        }
        return $this->result('skip', '', [], 0, 'Kein Bezug zu einer Anmeldung', $notes);
    }

    /**
     * Distribute the amount over the referenced registrations (oldest first, each fully, the rest to the last one) and decide
     * whether it may be booked automatically.
     */
    private function decide(array $tx, array $ids, string $reason, bool $mayAuto, string $conf, array $notes): array {
        $amount = (int) $tx['amount_cents'];
        usort($ids, fn($a, $b) => strcmp((string) $this->regs[$a]['created'], (string) $this->regs[$b]['created']) ?: $a <=> $b);
        $active = [];
        $manualPaid = [];
        foreach ($ids as $id) {
            $r = $this->regs[$id];
            if ($r['status'] === 'cancelled') {
                $notes[] = "{$r['label']} ist storniert – Zahlung nicht automatisch zuordnen (Platz evtl. vergeben), ggf. erstatten.";
                $mayAuto = false;
                continue;
            }
            if ($r['paid'] && $r['alloc_cents'] === 0 && $r['total_cents'] > 0) {
                $manualPaid[] = $id;
                continue;
            }
            if (self::open($r) <= 0 && $r['total_cents'] > 0) {
                $notes[] = "{$r['label']} ist schon bezahlt – Doppelzahlung? Dann erstatten.";
                $mayAuto = false;
                continue;
            }
            $active[] = $id;
        }
        // payment for a registration already ticked "paid" by hand: attach it as proof (no second mail, no overpayment)
        if ($manualPaid && !$active && count($ids) === count($manualPaid)) {
            $sum = array_sum(array_map(fn($id) => $this->regs[$id]['total_cents'], $manualPaid));
            $cash = array_filter($manualPaid, fn($id) => $this->regs[$id]['payment'] === 'cash');
            if ($sum === $amount && !$cash) {
                $notes[] = 'War schon von Hand als bezahlt markiert – die Buchung wird nur als Beleg zugeordnet (keine Mail).';
                return $this->result($this->autoAllowed($mayAuto, $tx, $manualPaid) ? 'auto' : 'review', $conf,
                    array_map(fn($id) => [$id, $this->regs[$id]['total_cents']], $manualPaid), 0, $reason, $notes);
            }
            $notes[] = $cash ? 'Als bar bezahlt markiert – jetzt zusätzlich Überweisung? Ggf. erstatten.'
                             : 'War schon von Hand als bezahlt markiert, Betrag weicht ab.';
            return $this->result('review', $conf === 'high' ? 'medium' : $conf, [], $amount, $reason, $notes, $ids);
        }
        foreach ($manualPaid as $id) {
            $notes[] = "{$this->regs[$id]['label']} war schon von Hand als bezahlt markiert.";
            $mayAuto = false;
        }
        if (!$active) {
            return $this->result('review', $conf === 'high' ? 'medium' : $conf, [], $amount, $reason, $notes, $ids);
        }
        $alloc = [];
        $rest = $amount;
        $open = 0;
        foreach ($active as $i => $id) {
            $o = self::open($this->regs[$id]);
            $open += $o;
            $take = min($rest, $o);   // oldest first, each fully; what is left goes to the next
            if ($take > 0) {
                $alloc[] = [$id, $take];
            }
            $rest -= $take;
        }
        $refund = max(0, $rest);
        if ($amount < $open) {
            $notes[] = 'Zu wenig: ' . self::eur($open - $amount) . ' fehlen noch (Teilzahlung).';
            $mayAuto = false;
        } elseif ($amount > $open) {
            $notes[] = 'Überzahlung: ' . self::eur($amount - $open) . ' zu viel (→ „Zu erstatten“).';
            $mayAuto = false;
        }
        foreach ($active as $id) {
            $how = $this->nameCheck($this->regs[$id], $tx);
            if ($how === '') {
                $notes[] = "Name passt nicht zu {$this->regs[$id]['label']} (Zahlung durch Dritte?).";
                $mayAuto = false;
            } elseif (!in_array($how, ['Name der Person = Auftraggeber*in', 'Rechnungsname = Auftraggeber*in'], true) && $tx['name'] !== '') {
                $payer = self::tokens($tx['name']);
                if (!array_intersect($this->regs[$id]['last_t'], $payer)) {
                    $notes[] = "Auftraggeber*in „{$tx['name']}“ ist nicht {$this->regs[$id]['first']} {$this->regs[$id]['last']} ($how).";
                }
            }
        }
        $status = $this->autoAllowed($mayAuto, $tx, $active) ? 'auto' : 'review';
        return $this->result($status, $status === 'auto' ? 'high' : ($conf === 'high' ? 'medium' : $conf), $alloc, $refund, $reason, $notes);
    }

    private function autoAllowed(bool $mayAuto, array $tx, array $ids): bool {
        return $mayAuto && !$this->opts['manual'] && $ids;
    }

    /** Up to MAX_GROUP registrations whose open amounts add up exactly. Returns [ids, ambiguous] or null. */
    private function subsetSum(array $ids, int $amount): ?array {
        $items = [];
        foreach ($ids as $id) {
            $o = self::open($this->regs[$id]);
            if ($o > 0 && $o <= $amount) {
                $items[] = [$id, $o];
            }
        }
        usort($items, fn($a, $b) => $b[1] <=> $a[1]);
        $found = [];
        $steps = 0;
        $walk = function (int $start, int $left, array $pick) use (&$walk, &$found, &$steps, $items) {
            if (++$steps > 20000 || count($found) > 1) {
                return;
            }
            if ($left === 0 && count($pick) >= 2) {
                $found[] = $pick;
                return;
            }
            if (count($pick) >= self::MAX_GROUP) {
                return;
            }
            for ($i = $start; $i < count($items); $i++) {
                if ($items[$i][1] <= $left) {
                    $walk($i + 1, $left - $items[$i][1], array_merge($pick, [$items[$i][0]]));
                }
            }
        };
        $walk(0, $amount, []);
        return $found ? [$found[0], count($found) > 1] : null;
    }

    private function result(string $status, string $conf, array $alloc, int $refund, string $reason, array $notes, array $related = []): array {
        return ['status' => $status, 'confidence' => $conf, 'alloc' => $alloc, 'refund_cents' => $refund, 'reason' => $reason,
                'notes' => array_values(array_unique($notes)), 'related' => array_values(array_unique(array_merge(array_column($alloc, 0), $related)))];
    }

    public static function eur(int $cents): string {
        return number_format($cents / 100, 2, ',', '.') . ' €';
    }
}
