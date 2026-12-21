<?php
/*
 * Bank statements in ISO 20022 CAMT format (camt.053 account statement, also camt.052 report and camt.054 notification):
 * credits that are booked (BOOK), batch bookings split into their single transactions, amounts in cents.
 * Also a small ZIP reader (banks deliver several XML files in one ZIP) and the payment source interface.
 * Pure PHP without WordPress; needs ext-dom and zlib.
 */

defined('ABSPATH') || defined('SWPA_TESTING') || exit;

final class SWPA_Camt_Exception extends RuntimeException {}

/** Source of incoming payments for the matching (CAMT files now; FinTS or PayPal webhooks could implement it later). */
interface SWPA_Payment_Source {
    /** Short label for the import log, e.g. the file name. */
    public function label(): string;

    /**
     * Credit transactions, each: booking_date (Y-m-d), value_date, amount_cents (int), currency, name (payer), name2 (ultimate payer),
     * iban (payer), purpose, e2e (EndToEndId), bank_ref (AcctSvcrRef, '' if none), account (own IBAN).
     */
    public function transactions(): array;

    /** Counters of what was left out: debit, pending, currency. */
    public function skipped(): array;

    /** Statement info for the import log: created (date-time of the file), from, to. */
    public function info(): array;
}

final class SWPA_Camt_Source implements SWPA_Payment_Source {
    private array $tx = [];
    private array $skipped = ['debit' => 0, 'pending' => 0, 'currency' => 0];
    private array $info = ['created' => '', 'from' => '', 'to' => ''];

    /** @param array $files name => content (CAMT XML or MT940) */
    public function __construct(private string $name, array $files) {
        foreach ($files as $data) {
            $r = SWPA_Mt940::looks($data) ? SWPA_Mt940::parse($data) : SWPA_Camt::parse($data);
            $this->tx = array_merge($this->tx, $r['tx']);
            foreach ($r['skipped'] as $k => $n) {
                $this->skipped[$k] += $n;
            }
            $this->info['created'] = max($this->info['created'], $r['created']);
            $this->info['from'] = $this->info['from'] === '' ? $r['from'] : min($this->info['from'], $r['from'] ?: $this->info['from']);
            $this->info['to'] = max($this->info['to'], $r['to']);
        }
    }

    public function label(): string {
        return $this->name;
    }

    public function transactions(): array {
        return $this->tx;
    }

    public function skipped(): array {
        return $this->skipped;
    }

    public function info(): array {
        return $this->info;
    }

    /** Build from an uploaded file: CAMT .xml, .zip with CAMT files, or MT940 (.sta/.txt). Throws SWPA_Camt_Exception. */
    public static function fromFile(string $path, string $name): self {
        $data = (string) file_get_contents($path);
        if (str_starts_with($data, "PK\x03\x04")) {
            return new self($name, SWPA_Zip::xmlFiles($data));
        }
        if (!preg_match('/^\s*(<\?xml|<Document)/', ltrim($data, "\xEF\xBB\xBF")) && !SWPA_Mt940::looks($data)) {
            throw new SWPA_Camt_Exception('Die Datei ist weder CAMT (XML/ZIP) noch MT940.');
        }
        return new self($name, [$name => $data]);
    }
}

final class SWPA_Camt {
    /**
     * Parse one CAMT XML document. Returns ['tx' => [...], 'skipped' => [...], 'created', 'from', 'to'].
     * External entities and DTDs are refused (no network, no XXE).
     */
    public static function parse(string $xml): array {
        $xml = ltrim($xml, "\xEF\xBB\xBF");
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new SWPA_Camt_Exception('XML mit DOCTYPE/ENTITY wird aus Sicherheitsgründen nicht gelesen.');
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || !$dom->documentElement || $dom->documentElement->localName !== 'Document') {
            throw new SWPA_Camt_Exception('Keine gültige CAMT-Datei (XML fehlerhaft oder kein ISO-20022-Dokument).');
        }
        $root = null;
        foreach (['BkToCstmrStmt' => 'Stmt', 'BkToCstmrAcctRpt' => 'Rpt', 'BkToCstmrDbtCdtNtfctn' => 'Ntfctn'] as $msg => $part) {
            if ($m = self::child($dom->documentElement, $msg)) {
                $root = [$m, $part];
                break;
            }
        }
        if (!$root) {
            throw new SWPA_Camt_Exception('Keine CAMT-Kontoauszugsdatei (camt.053/052/054 erwartet).');
        }
        [$msg, $part] = $root;
        $out = ['tx' => [], 'skipped' => ['debit' => 0, 'pending' => 0, 'currency' => 0],
                'created' => self::text($msg, 'GrpHdr/CreDtTm'), 'from' => '', 'to' => ''];
        foreach (self::children($msg, $part) as $stmt) {
            $account = strtoupper(self::text($stmt, 'Acct/Id/IBAN'));
            $from = substr(self::text($stmt, 'FrToDt/FrDtTm'), 0, 10);
            $to = substr(self::text($stmt, 'FrToDt/ToDtTm'), 0, 10);
            $out['from'] = $out['from'] === '' ? $from : min($out['from'], $from ?: $out['from']);
            $out['to'] = max($out['to'], $to);
            foreach (self::children($stmt, 'Ntry') as $ntry) {
                self::entry($ntry, $account, $out);
            }
        }
        return $out;
    }

    private static function entry(DOMElement $ntry, string $account, array &$out): void {
        if (self::text($ntry, 'CdtDbtInd') !== 'CRDT') {
            $out['skipped']['debit']++;
            return;
        }
        $sts = self::text($ntry, 'Sts/Cd') ?: self::text($ntry, 'Sts');   // version 08+: <Sts><Cd>BOOK</Cd></Sts>
        if ($sts !== 'BOOK') {
            $out['skipped']['pending']++;
            return;
        }
        $amtNode = self::node($ntry, 'Amt');
        if (!$amtNode || strtoupper($amtNode->getAttribute('Ccy')) !== 'EUR') {
            $out['skipped']['currency']++;
            return;
        }
        $total = self::cents($amtNode->textContent);
        $book = self::date($ntry, 'BookgDt');
        $value = self::date($ntry, 'ValDt');
        $entryRef = self::text($ntry, 'AcctSvcrRef');
        $info = self::text($ntry, 'AddtlNtryInf');
        $details = [];
        foreach (self::children($ntry, 'NtryDtls') as $nd) {
            foreach (self::children($nd, 'TxDtls') as $td) {
                $details[] = $td;
            }
        }
        // batch booking: split into the single transactions if every one has its own amount and they add up
        $amounts = [];
        if (count($details) > 1) {
            foreach ($details as $td) {
                $a = self::node($td, 'Amt') ?: self::node($td, 'AmtDtls/TxAmt/Amt');
                $amounts[] = $a && strtoupper($a->getAttribute('Ccy') ?: 'EUR') === 'EUR' ? self::cents($a->textContent) : null;
            }
            if (in_array(null, $amounts, true) || array_sum($amounts) !== $total) {
                $amounts = [];
            }
        }
        if (!$details || (count($details) > 1 && !$amounts)) {
            // no details, or a batch that cannot be split: one transaction with the entry amount
            $first = $details[0] ?? null;
            $out['tx'][] = self::tx($first, $total, $book, $value, $entryRef, $info, $account, count($details) > 1 ? 'Sammelbuchung (nicht aufteilbar)' : '');
            return;
        }
        foreach ($details as $i => $td) {
            $ref = self::text($td, 'Refs/AcctSvcrRef');
            if ($ref === '' && $entryRef !== '' && count($details) > 1) {
                $ref = $entryRef . '#' . ($i + 1);   // batch: one bank reference for all, make it unique per part
            }
            $out['tx'][] = self::tx($td, $amounts[$i] ?? $total, $book, $value, $ref !== '' ? $ref : $entryRef, $info, $account, '');
        }
    }

    private static function tx(?DOMElement $td, int $cents, string $book, string $value, string $ref, string $info, string $account, string $note): array {
        $party = fn(string $role) => $td ? (self::text($td, "RltdPties/$role/Nm") ?: self::text($td, "RltdPties/$role/Pty/Nm")) : '';
        $purpose = [];
        if ($td) {
            foreach (self::children(self::node($td, 'RmtInf') ?? $td, 'Ustrd') as $u) {
                $purpose[] = trim($u->textContent);
            }
            $strd = self::text($td, 'RmtInf/Strd/CdtrRefInf/Ref');
            if ($strd !== '') {
                $purpose[] = $strd;
            }
            if (!$purpose && ($add = self::text($td, 'AddtlTxInf')) !== '') {
                $purpose[] = $add;
            }
        }
        if (!$purpose && $info !== '') {
            $purpose[] = $info;
        }
        $e2e = $td ? self::text($td, 'Refs/EndToEndId') : '';
        if (strtoupper($e2e) === 'NOTPROVIDED') {
            $e2e = '';
        }
        $ref = strtoupper($ref) === 'NONREF' ? '' : $ref;
        return [
            'booking_date' => $book, 'value_date' => $value, 'amount_cents' => $cents, 'currency' => 'EUR',
            'name' => self::clean($party('Dbtr'), 140), 'name2' => self::clean($party('UltmtDbtr'), 140),
            'iban' => strtoupper((string) preg_replace('/\s+/', '', $td ? self::text($td, 'RltdPties/DbtrAcct/Id/IBAN') : '')),
            'purpose' => self::clean(implode(' ', array_filter($purpose, fn($p) => $p !== '')), 500),
            'e2e' => self::clean($e2e, 64), 'bank_ref' => self::clean($ref, 64), 'account' => $account, 'note' => $note,
        ];
    }

    /** "123.45" -> 12345. Up to 2 decimals (more only if they are zeros). */
    public static function cents(string $s): int {
        $s = trim($s);
        if (!preg_match('/^(\d{1,13})(?:\.(\d{1,5}))?$/', $s, $m)) {
            throw new SWPA_Camt_Exception("Ungültiger Betrag „{$s}“.");
        }
        $frac = $m[2] ?? '';
        if (strlen($frac) > 2 && trim(substr($frac, 2), '0') !== '') {
            throw new SWPA_Camt_Exception("Betrag mit mehr als 2 Nachkommastellen „{$s}“.");
        }
        return (int) $m[1] * 100 + (int) str_pad(substr($frac, 0, 2), 2, '0');
    }

    public static function clean(string $s, int $max): string {
        $s = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $s)));
        return mb_substr($s, 0, $max, 'UTF-8');
    }

    private static function date(DOMElement $n, string $tag): string {
        $d = self::text($n, "$tag/Dt") ?: substr(self::text($n, "$tag/DtTm"), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
    }

    /* namespace-independent navigation (camt versions use different namespaces) */

    private static function child(DOMNode $n, string $name): ?DOMElement {
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $name) {
                return $c;
            }
        }
        return null;
    }

    /** @return DOMElement[] */
    private static function children(DOMNode $n, string $name): array {
        $out = [];
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $name) {
                $out[] = $c;
            }
        }
        return $out;
    }

    private static function node(DOMNode $n, string $path): ?DOMElement {
        foreach (explode('/', $path) as $p) {
            $n = self::child($n, $p);
            if (!$n) {
                return null;
            }
        }
        return $n instanceof DOMElement ? $n : null;
    }

    private static function text(DOMNode $n, string $path): string {
        $e = self::node($n, $path);
        return $e ? trim($e->textContent) : '';
    }
}

/** Read the XML files from a ZIP archive (stored or deflated). Limits against huge or nested archives. */
final class SWPA_Zip {
    public static function xmlFiles(string $zip, int $maxFiles = 100, int $maxBytes = 30 * 1024 * 1024): array {
        $eocd = strrpos(substr($zip, -66000), "PK\x05\x06");
        if ($eocd === false) {
            throw new SWPA_Camt_Exception('ZIP-Datei beschädigt (Verzeichnis fehlt).');
        }
        $eocd += max(0, strlen($zip) - 66000);
        $e = unpack('vdisk/vcddisk/vcount/vtotal/Vsize/Voffset', substr($zip, $eocd + 4, 16));
        if ($e['total'] > $maxFiles * 5 || $e['offset'] === 0xFFFFFFFF) {
            throw new SWPA_Camt_Exception('ZIP-Datei mit zu vielen Einträgen oder im ZIP64-Format.');
        }
        $out = [];
        $sum = 0;
        $p = $e['offset'];
        for ($i = 0; $i < $e['total']; $i++) {
            if (substr($zip, $p, 4) !== "PK\x01\x02") {
                throw new SWPA_Camt_Exception('ZIP-Datei beschädigt (Eintrag).');
            }
            $c = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/viattr/Vxattr/Vlocal', substr($zip, $p + 4, 42));
            $name = substr($zip, $p + 46, $c['nlen']);
            $p += 46 + $c['nlen'] + $c['xlen'] + $c['clen'];
            if (str_ends_with($name, '/') || !preg_match('/\.xml$/i', $name) || str_contains($name, '__MACOSX')) {
                continue;
            }
            if ($c['flags'] & 1) {
                throw new SWPA_Camt_Exception('Verschlüsselte ZIP-Dateien werden nicht unterstützt.');
            }
            if (count($out) >= $maxFiles || ($sum += $c['usize']) > $maxBytes) {
                throw new SWPA_Camt_Exception('ZIP-Datei zu groß (zu viele oder zu große XML-Dateien).');
            }
            $l = unpack('vnlen/vxlen', substr($zip, $c['local'] + 26, 4));
            $data = substr($zip, $c['local'] + 30 + $l['nlen'] + $l['xlen'], $c['csize']);
            if ($c['method'] === 8) {
                $data = @gzinflate($data, $c['usize'] + 1);
            } elseif ($c['method'] !== 0) {
                throw new SWPA_Camt_Exception('ZIP-Kompression wird nicht unterstützt.');
            }
            if ($data === false || strlen($data) !== $c['usize'] || (crc32($data) & 0xFFFFFFFF) !== $c['crc']) {
                throw new SWPA_Camt_Exception('ZIP-Datei beschädigt (Prüfsumme).');
            }
            $out[basename($name)] = $data;
        }
        if (!$out) {
            throw new SWPA_Camt_Exception('Die ZIP-Datei enthält keine XML-Dateien.');
        }
        return $out;
    }
}
