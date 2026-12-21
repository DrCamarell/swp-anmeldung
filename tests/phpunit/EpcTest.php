<?php
/* EPC QR payload (GiroCode, EPC069-12 version 002). All bank data is invented. */

use PHPUnit\Framework\TestCase;

final class EpcTest extends TestCase {
    private const IBAN = 'DE21 1234 5678 0000 0123 45';

    public function testIbanValidation(): void {
        $this->assertSame('DE21123456780000012345', SWPA_Epc::iban(self::IBAN));
        $this->assertSame('DE21123456780000012345', SWPA_Epc::iban('de21123456780000012345'));
        $this->assertSame('', SWPA_Epc::iban('DE22 1234 5678 0000 0123 45'), 'wrong check digits');
        $this->assertSame('', SWPA_Epc::iban('DE00 0000 0000 0000 0000 00'));
        $this->assertSame('', SWPA_Epc::iban(''));
    }

    public function testBicIsOptional(): void {
        $this->assertSame('TESTDEXX', SWPA_Epc::bic('testdexx'));
        $this->assertSame('TESTDEXX123', SWPA_Epc::bic('TESTDEXX123'));
        $this->assertSame('', SWPA_Epc::bic('TEST'));
        $this->assertSame('', SWPA_Epc::bic(''));
    }

    public function testAmountInCents(): void {
        $this->assertSame('EUR40.00', SWPA_Epc::amount(4000));
        $this->assertSame('EUR0.01', SWPA_Epc::amount(1));
        $this->assertSame('EUR1234.56', SWPA_Epc::amount(123456));
    }

    public function testPayloadLines(): void {
        $p = SWPA_Epc::payload('Testverein e.V.', self::IBAN, 'TESTDEXX', 6750, 'TST-TDS2027-001 Müller');
        $this->assertSame(['BCD', '002', '1', 'SCT', 'TESTDEXX', 'Testverein e.V.', 'DE21123456780000012345', 'EUR67.50', '', '',
                           'TST-TDS2027-001 Müller'], explode("\n", $p));
    }

    public function testPayloadWithoutBicAndLongTexts(): void {
        $p = SWPA_Epc::payload(str_repeat('N', 80), self::IBAN, '', 100, "Zeile 1\nZeile 2 " . str_repeat('x', 200));
        $l = explode("\n", $p);
        $this->assertCount(11, $l);
        $this->assertSame('', $l[4]);
        $this->assertSame(70, mb_strlen($l[5]));
        $this->assertSame(140, mb_strlen($l[10]));
        $this->assertStringStartsWith('Zeile 1 Zeile 2', $l[10]);
        $this->assertLessThanOrEqual(331, strlen($p));
    }

    public function testNoPayloadForInvalidInput(): void {
        $this->assertSame('', SWPA_Epc::payload('Verein', 'DE00 0000', '', 100, 'x'));
        $this->assertSame('', SWPA_Epc::payload('', self::IBAN, '', 100, 'x'));
        $this->assertSame('', SWPA_Epc::payload('Verein', self::IBAN, '', 0, 'x'));
    }
}
