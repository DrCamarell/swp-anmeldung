<?php
/*
 * Matching scenarios with the invented statement tests/camt/szenarien_053_v02.xml against invented registrations.
 * Reference = existing invoice number (no check digit), see includes/payment/matcher.php.
 */

use PHPUnit\Framework\TestCase;

final class MatcherTest extends TestCase {
    private static array $tx = [];

    public static function setUpBeforeClass(): void {
        foreach (SWPA_Camt::parse((string) file_get_contents(__DIR__ . '/../camt/szenarien_053_v02.xml'))['tx'] as $t) {
            self::$tx[$t['bank_ref']] = $t;
        }
    }

    public static function regs(array $change = []): array {
        $r = fn($id, $n, $first, $last, $club, $eur, $extra = []) => $extra + ['id' => $id, 'numbers' => ["TST-TDS2027-$n"], 'first' => $first,
            'last' => $last, 'bill_name' => "$first $last", 'club' => $club, 'total_cents' => $eur * 100, 'alloc_cents' => 0, 'paid' => false,
            'status' => 'registered', 'payment' => 'transfer', 'created' => '2026-12-20 10:00:00', 'ibans' => []];
        $all = [
            $r(101, '001', 'Erika', 'Mustermann', 'Fechtclub Musterstadt', 40, ['created' => '2026-12-13 20:01:00']),
            $r(102, '002', 'Hans', 'Beispiel', 'Schwertgilde Nord', 60),
            $r(103, '003', 'Lena', 'Probe', 'Schwertgilde Nord', 55),
            $r(105, '005', 'Paul', 'Kurz', 'Fechtclub Musterstadt', 40, ['created' => '2026-12-15 09:00:00']),
            $r(106, '006', 'Maria', 'Lang', 'Fechtclub Musterstadt', 60, ['created' => '2026-12-16 09:00:00']),
            $r(107, '007', 'Tom', 'Teil', '', 60),
            $r(108, '008', 'Ulla', 'Ueber', '', 40),
            $r(109, '009', 'Doris', 'Dritt', '', 40),
            $r(110, '010', 'Sven', 'Storno', '', 40, ['status' => 'cancelled']),
            $r(111, '011', 'Kai', 'Klein', '', 40, ['created' => '2026-12-17 09:00:00']),
            $r(112, '012', 'Gina', 'Gross', '', 60, ['created' => '2026-12-18 09:00:00']),
            $r(113, '021', 'Bert', 'Typo', '', 55),
            $r(114, '014', 'Hanna', 'Hand', '', 40, ['paid' => true]),
            $r(115, '020', 'Otto', 'Alt', '', 45, ['old_numbers' => ['TST-TDS2027-015']]),
            $r(116, '016', 'Ida', 'Anders', '', 35, ['created' => '2027-01-02 12:00:00']),
        ];
        foreach ($all as $i => $reg) {
            $all[$i] = array_replace($reg, $change[$reg['id']] ?? []);
        }
        return $all;
    }

    private function m(string $ref, array $opts = [], array $change = []): array {
        $m = new SWPA_Pay_Matcher($this->regs($change), $opts + ['keywords' => ['TDS', 'TORNEO', 'SPADA', 'TURNIER', 'ANMELDUNG']]);
        return $m->match(self::$tx[$ref]);
    }

    public function testExactMatchIsBookedAutomatically(): void {
        $r = $this->m('BREF-0001');
        $this->assertSame('auto', $r['status']);
        $this->assertSame('high', $r['confidence']);
        $this->assertSame([[101, 4000]], $r['alloc']);
        $this->assertSame(0, $r['refund_cents']);
        $this->assertSame('Rechnungsnummer im Verwendungszweck', $r['reason']);
    }

    public function testEverythingManualSetting(): void {
        $r = $this->m('BREF-0001', ['manual' => true]);
        $this->assertSame('review', $r['status']);
        $this->assertSame([[101, 4000]], $r['alloc']);
    }

    public function testTypoInReferenceGivesProposal(): void {
        $r = $this->m('BREF-0002');   // 024 instead of 021
        $this->assertSame('review', $r['status']);
        $this->assertSame('medium', $r['confidence']);
        $this->assertSame([[113, 5500]], $r['alloc']);
        $this->assertSame('Rechnungsnummer mit Tippfehler', $r['reason']);
    }

    public function testSwappedDigitsPointingToAnotherRegistration(): void {
        $r = $this->m('BREF-0003');   // 012 (Gina Gross, 60 €) instead of 021 (Bert Typo, 55 €)
        $this->assertSame('review', $r['status']);
        $this->assertSame([[113, 5500]], $r['alloc']);
        $this->assertStringContainsString('Tippfehler', implode(' ', $r['notes']));
    }

    public function testReferenceWithSpacesLowerCaseAndLetterO(): void {
        $r = $this->m('BREF-0004');   // "tst tds 2027 - 0O3 probe"
        $this->assertSame('auto', $r['status']);
        $this->assertSame([[103, 5500]], $r['alloc']);
    }

    public function testTwoReferencesInOnePayment(): void {
        $r = $this->m('BREF-0005');
        $this->assertSame('auto', $r['status']);
        $this->assertSame([[111, 4000], [112, 6000]], $r['alloc']);
        $this->assertSame('Mehrere Rechnungsnummern im Verwendungszweck', $r['reason']);
    }

    public function testBatchPaymentWithoutReferenceFromClub(): void {
        $r = $this->m('BREF-0006');   // Schwertgilde Nord pays 115 € = Hans 60 + Lena 55
        $this->assertSame('review', $r['status']);
        $this->assertSame([102, 103], array_column($r['alloc'], 0));
        $this->assertSame(11500, array_sum(array_column($r['alloc'], 1)));
        $this->assertStringContainsString('Sammelzahlung', $r['reason']);
    }

    public function testClubPaysSeveralRegistrationsWithReferences(): void {
        $r = $this->m('BREF-0007');
        $this->assertSame('auto', $r['status']);
        $this->assertSame([[105, 4000], [106, 6000]], $r['alloc']);
        $this->assertStringContainsString('Verein', implode(' ', $r['notes']));
    }

    public function testPartialPayment(): void {
        $r = $this->m('BREF-0008');
        $this->assertSame('review', $r['status']);
        $this->assertSame([[107, 4000]], $r['alloc']);
        $this->assertStringContainsString('20,00 € fehlen', implode(' ', $r['notes']));
        // the rest arrives later: then it is exact and automatic
        $m = new SWPA_Pay_Matcher($this->regs([107 => ['alloc_cents' => 4000]]));
        $rest = $m->match(['amount_cents' => 2000, 'name' => 'Tom Teil', 'purpose' => 'TST-TDS2027-007 Teil Rest', 'booking_date' => '2027-01-20']);
        $this->assertSame('auto', $rest['status']);
        $this->assertSame([[107, 2000]], $rest['alloc']);
    }

    public function testOverpaymentGoesToRefund(): void {
        $r = $this->m('BREF-0009');
        $this->assertSame('review', $r['status']);
        $this->assertSame([[108, 4000]], $r['alloc']);
        $this->assertSame(1000, $r['refund_cents']);
        $this->assertStringContainsString('Überzahlung: 10,00 €', implode(' ', $r['notes']));
    }

    public function testPaymentByThirdPartyWithReference(): void {
        $r = $this->m('BREF-0010');   // "Mama Muster" pays for Doris Dritt
        $this->assertSame('auto', $r['status']);
        $this->assertSame([[109, 4000]], $r['alloc']);
        $this->assertStringContainsString('„Mama Muster“ ist nicht Doris Dritt', implode(' ', $r['notes']));
    }

    public function testPaymentForCancelledRegistration(): void {
        $r = $this->m('BREF-0011');
        $this->assertSame('review', $r['status']);
        $this->assertSame([], $r['alloc']);
        $this->assertSame(4000, $r['refund_cents']);
        $this->assertStringContainsString('storniert', implode(' ', $r['notes']));
    }

    public function testForeignCreditIsNotKept(): void {
        $r = $this->m('BREF-0013');   // membership fee
        $this->assertSame('skip', $r['status']);
        $this->assertSame([], $r['alloc']);
    }

    public function testBatchBookingPartsAreMatchedSingly(): void {
        $this->assertSame([[102, 6000]], $this->m('BREF-0015#1')['alloc']);
        $this->assertSame('auto', $this->m('BREF-0015#1')['status']);
        $amountOnly = $this->m('BREF-0015#2');   // "Torneo di Spada Anmeldung", 35 € = only open registration with that amount
        $this->assertSame('review', $amountOnly['status']);
        $this->assertSame('low', $amountOnly['confidence']);
        $this->assertSame([[116, 3500]], $amountOnly['alloc']);
        $proof = $this->m('BREF-0015#3');   // registration already ticked "paid" by hand
        $this->assertSame('auto', $proof['status']);
        $this->assertSame([[114, 4000]], $proof['alloc']);
        $this->assertStringContainsString('nur als Beleg', implode(' ', $proof['notes']));
    }

    public function testAmountOnlyOutsideWindowOrWithoutKeyword(): void {
        $r = $this->m('BREF-0015#2', [], [116 => ['created' => '2026-11-01 10:00:00']]);
        $this->assertSame('unmatched', $r['status'], 'keyword but no registration in the window: kept as not assignable');
        $m = new SWPA_Pay_Matcher($this->regs(), ['keywords' => []]);
        $this->assertSame('skip', $m->match(self::$tx['BREF-0015#2'])['status'], 'no keyword: no relation, not stored');
    }

    public function testOldInvoiceNumberGivesProposal(): void {
        $r = $this->m('BREF-0016');
        $this->assertSame('review', $r['status']);
        $this->assertSame([[115, 4500]], $r['alloc']);
        $this->assertStringContainsString('alte (ersetzte) Rechnungsnummer', implode(' ', $r['notes']));
    }

    public function testCashPayerAlreadyPaid(): void {
        $r = $this->m('BREF-0015#3', [], [114 => ['payment' => 'cash']]);
        $this->assertSame('review', $r['status']);
        $this->assertSame(4000, $r['refund_cents']);
    }

    public function testDoublePaymentOfPaidRegistration(): void {
        $r = $this->m('BREF-0001', [], [101 => ['alloc_cents' => 4000, 'paid' => true]]);
        $this->assertSame('review', $r['status']);
        $this->assertSame(4000, $r['refund_cents']);
    }

    public function testNameWithoutReferenceAndExactAmount(): void {
        $m = new SWPA_Pay_Matcher($this->regs());
        $r = $m->match(['amount_cents' => 6000, 'name' => 'Hans Beispiel', 'purpose' => 'Turnier Januar', 'booking_date' => '2027-01-05']);
        $this->assertSame('review', $r['status']);
        $this->assertSame('medium', $r['confidence']);
        $this->assertSame([[102, 6000]], $r['alloc']);
        // known IBAN from an earlier payment of this person
        $m = new SWPA_Pay_Matcher($this->regs([107 => ['ibans' => ['DE89 3704 0044 0532 0130 00']]]));
        $r = $m->match(['amount_cents' => 6000, 'name' => 'Firma XY', 'iban' => 'DE89370400440532013000', 'purpose' => 'Rechnung', 'booking_date' => '2027-01-05']);
        $this->assertSame([[107, 6000]], $r['alloc']);
        $this->assertStringContainsString('IBAN', $r['reason']);
    }

    public function testTestSeriesDoesNotBookRealRegistration(): void {
        $m = new SWPA_Pay_Matcher($this->regs());
        $r = $m->match(['amount_cents' => 4000, 'name' => 'Erika Mustermann', 'purpose' => 'TEST-TST-TDS2027-001 Mustermann', 'booking_date' => '2027-01-05']);
        $this->assertNotSame('auto', $r['status']);
    }

    public function testTestRegistrationsOnlyWithTheirNumber(): void {
        $test = [116 => ['test' => true, 'numbers' => ['TEST-TST-TDS2027-016']]];
        $r = $this->m('BREF-0015#2', [], $test);   // amount-only would hit 116
        $this->assertSame('unmatched', $r['status']);
        $m = new SWPA_Pay_Matcher($this->regs($test + [103 => ['test' => true]]));
        $r = $m->match(self::$tx['BREF-0006']);   // club batch: Lena Probe is a test registration now
        $this->assertNotContains(103, array_column($r['alloc'], 0));
        $r = $m->match(['amount_cents' => 3500, 'name' => 'Ida Anders', 'purpose' => 'TEST-TST-TDS2027-016 Anders', 'booking_date' => '2027-01-05']);
        $this->assertSame([[116, 3500]], $r['alloc'], 'with the test number it still matches (for trying it out)');
    }

    public function testAppliedAllocationsAreSeenByLaterPayments(): void {
        $m = new SWPA_Pay_Matcher($this->regs());
        $first = $m->match(self::$tx['BREF-0001']);
        $this->assertSame('auto', $first['status']);
        $m->applied(101, 4000, true);
        $again = $m->match(self::$tx['BREF-0001']);
        $this->assertSame('review', $again['status'], 'second payment of the same invoice');
        $this->assertSame(4000, $again['refund_cents']);
    }

    public function testDistance(): void {
        $this->assertSame(1, SWPA_Pay_Matcher::distance('2027021', '2027012'));
        $this->assertSame(1, SWPA_Pay_Matcher::distance('021', '024'));
        $this->assertSame(2, SWPA_Pay_Matcher::distance('021', '120'));
        $this->assertSame(0, SWPA_Pay_Matcher::distance('001', '001'));
    }
}
