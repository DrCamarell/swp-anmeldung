<?php
/* MT940 import: invented statement tests/camt/szenarien_mt940.sta with the same cases as the CAMT file. */

use PHPUnit\Framework\TestCase;

final class Mt940Test extends TestCase {
    private const DIR = __DIR__ . '/../camt/';
    private static array $r = [];

    public static function setUpBeforeClass(): void {
        self::$r = SWPA_Mt940::parse((string) file_get_contents(self::DIR . 'szenarien_mt940.sta'));
    }

    private function byName(string $name): array {
        $hit = array_values(array_filter(self::$r['tx'], fn($t) => $t['name'] === $name));
        $this->assertNotEmpty($hit, "no transaction from $name");
        return $hit[0];
    }

    public function testDetection(): void {
        $this->assertTrue(SWPA_Mt940::looks((string) file_get_contents(self::DIR . 'szenarien_mt940.sta')));
        $this->assertFalse(SWPA_Mt940::looks((string) file_get_contents(self::DIR . 'einfach_053_v08.xml')));
        $this->assertFalse(SWPA_Mt940::looks("Datum;Betrag;Verwendungszweck\n01.01.2027;40,00;Test\n"));
    }

    public function testCreditsOnly(): void {
        $this->assertSame(['debit' => 2, 'pending' => 0, 'currency' => 0], self::$r['skipped'], 'debit and reversal (RC) skipped');
        $this->assertCount(19, self::$r['tx']);
        $this->assertSame('2026-12-31', self::$r['from']);
        $this->assertSame('2027-01-09', self::$r['to']);
    }

    public function testFields(): void {
        $t = $this->byName('Erika Mustermann');
        $this->assertSame(4000, $t['amount_cents']);
        $this->assertSame('2027-01-04', $t['booking_date']);
        $this->assertSame('TST-TDS2027-001 Mustermann', $t['purpose'], 'purpose cut inside a word at 27 characters');
        $this->assertSame('E2E-ERIKA-1', $t['e2e']);
        $this->assertSame('DE63200500000000111111', $t['iban']);
        $this->assertSame('DE21123456780000012345', $t['account']);
        $this->assertSame('', $t['bank_ref'], 'MT940 bank references are not unique everywhere: not used');
    }

    public function testUmlautsAndDifferentPayer(): void {
        $t = $this->byName('Jürgen Müller-Weiß');
        $this->assertSame('Jörg Müller', $t['name2']);
        $this->assertSame('TST-TDS2027-016 Anders Teilnahme für Ida Anders', $t['purpose']);
    }

    public function testYearBoundaryAndFreeText(): void {
        $t = $this->byName('Neujahr Zahler');
        $this->assertSame('2026-12-31', $t['value_date']);
        $this->assertSame('2027-01-02', $t['booking_date']);
        $free = array_values(array_filter(self::$r['tx'], fn($t) => $t['amount_cents'] === 2000))[0];
        $this->assertSame('Bareinzahlung Kasse Turnier Startgeld Sonstige', $free['purpose']);
        $this->assertSame('', $free['name']);
    }

    public function testOtherCurrencySkipped(): void {
        $r = SWPA_Mt940::parse((string) file_get_contents(self::DIR . 'usd_mt940.sta'));
        $this->assertSame([], $r['tx']);
        $this->assertSame(1, $r['skipped']['currency']);
    }

    public function testBrokenLineIsRefused(): void {
        $this->expectException(SWPA_Camt_Exception::class);
        SWPA_Mt940::parse(":20:X\n:25:DE21123456780000012345\n:60F:C270101EUR0,00\n:61:2701XXC40,00NTRFNONREF\n:86:Test\n-");
    }

    /** Same cases as the CAMT file: same data, same matching result. */
    public function testSameResultAsCamt(): void {
        $camt = [];
        foreach (SWPA_Camt::parse((string) file_get_contents(self::DIR . 'szenarien_053_v02.xml'))['tx'] as $t) {
            $camt[$t['name'] . '|' . $t['amount_cents'] . '|' . $t['purpose']] = $t;
        }
        $m = new SWPA_Pay_Matcher(MatcherTest::regs(), ['keywords' => ['TDS', 'TORNEO', 'SPADA', 'TURNIER', 'ANMELDUNG']]);
        $same = 0;
        foreach (self::$r['tx'] as $t) {
            $c = $camt[$t['name'] . '|' . $t['amount_cents'] . '|' . $t['purpose']] ?? null;
            if (!$c) {
                continue;
            }
            $same++;
            $this->assertSame($c['iban'], $t['iban'], $t['name']);
            $a = $m->match($c);
            $b = $m->match($t);
            $this->assertSame([$a['status'], $a['alloc'], $a['refund_cents']], [$b['status'], $b['alloc'], $b['refund_cents']], $t['name'] . ': ' . $t['purpose']);
        }
        $this->assertSame(16, $same, 'all 16 cases of the CAMT file found with identical name, amount and purpose');
    }

    public function testThroughTheUploadSource(): void {
        $tmp = tempnam(sys_get_temp_dir(), 'swpa');
        copy(self::DIR . 'szenarien_mt940.sta', $tmp);
        $src = SWPA_Camt_Source::fromFile($tmp, 'umsaetze.sta');
        unlink($tmp);
        $this->assertCount(19, $src->transactions());
        $this->assertSame(2, $src->skipped()['debit']);
    }
}
