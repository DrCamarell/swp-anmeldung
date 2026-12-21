<?php
/* CAMT parser and ZIP reader with the invented files in tests/camt/. */

use PHPUnit\Framework\TestCase;

final class CamtTest extends TestCase {
    private const DIR = __DIR__ . '/../camt/';

    private function parse(string $file): array {
        return SWPA_Camt::parse((string) file_get_contents(self::DIR . $file));
    }

    public function testOnlyBookedEuroCreditsAndBatchSplit(): void {
        $r = $this->parse('szenarien_053_v02.xml');
        $this->assertSame(['debit' => 1, 'pending' => 1, 'currency' => 1], $r['skipped'], 'debits, pending and USD are left out');
        $this->assertCount(16, $r['tx'], '14 booked EUR credits, one of them a batch of 3');
        $this->assertSame('2027-01-02', $r['from']);
        $this->assertSame('2027-01-09', $r['to']);
        $first = $r['tx'][0];
        $this->assertSame(4000, $first['amount_cents']);
        $this->assertIsInt($first['amount_cents']);
        $this->assertSame('2027-01-04', $first['booking_date']);
        $this->assertSame('Erika Mustermann', $first['name']);
        $this->assertSame('TST-TDS2027-001 Mustermann', $first['purpose']);
        $this->assertSame('E2E-ERIKA-1', $first['e2e']);
        $this->assertSame('BREF-0001', $first['bank_ref']);
        $this->assertSame('DE21123456780000012345', $first['account']);
        $this->assertMatchesRegularExpression('/^DE\d{2}2005/', $first['iban']);
        $batch = array_values(array_filter($r['tx'], fn($t) => str_starts_with($t['bank_ref'], 'BREF-0015')));
        $this->assertSame([6000, 3500, 4000], array_column($batch, 'amount_cents'));
        $this->assertSame(['BREF-0015#1', 'BREF-0015#2', 'BREF-0015#3'], array_column($batch, 'bank_ref'), 'unique reference per part');
        $two = array_values(array_filter($r['tx'], fn($t) => $t['bank_ref'] === 'BREF-0005'))[0];
        $this->assertSame('TST-TDS2027-011 Klein, TST-TDS2027-012 Gross', $two['purpose'], 'several Ustrd lines joined');
        $this->assertSame('', $r['tx'][1]['e2e'], 'NOTPROVIDED is dropped');
    }

    public function testNewerSchemaVersion08(): void {
        $r = $this->parse('einfach_053_v08.xml');
        $this->assertSame(1, $r['skipped']['debit']);
        $this->assertCount(2, $r['tx']);
        $this->assertSame('Erika Mustermann', $r['tx'][0]['name'], 'name under <Pty>');
        $this->assertSame('Erika M.', $r['tx'][0]['name2'], 'ultimate debtor');
        $this->assertSame(6000, $r['tx'][1]['amount_cents']);
        $this->assertSame('Gutschrift ohne Details', $r['tx'][1]['purpose'], 'entry without details: additional info as purpose');
    }

    public function testCamt052Report(): void {
        $r = $this->parse('umsaetze_052_v02.xml');
        $this->assertCount(1, $r['tx']);
        $this->assertSame(1, $r['skipped']['debit']);
    }

    public function testExternalEntitiesAreRefused(): void {
        $this->expectException(SWPA_Camt_Exception::class);
        $this->parse('xxe.xml');
    }

    public function testNoCamtDocument(): void {
        $this->expectException(SWPA_Camt_Exception::class);
        SWPA_Camt::parse('<?xml version="1.0"?><Document xmlns="urn:x"><Other/></Document>');
    }

    public function testBrokenXml(): void {
        $this->expectException(SWPA_Camt_Exception::class);
        SWPA_Camt::parse('<Document><BkToCstmrStmt>');
    }

    public function testAmountsInCentsWithoutFloats(): void {
        $this->assertSame(4000, SWPA_Camt::cents('40'));
        $this->assertSame(4050, SWPA_Camt::cents('40.5'));
        $this->assertSame(4050, SWPA_Camt::cents('40.50'));
        $this->assertSame(4050, SWPA_Camt::cents('40.500'));
        $this->assertSame(1, SWPA_Camt::cents('0.01'));
        $this->assertSame(1999999, SWPA_Camt::cents('19999.99'));
        foreach (['40.505', '1,00', '-5.00', ''] as $bad) {
            try {
                SWPA_Camt::cents($bad);
                $this->fail("accepted $bad");
            } catch (SWPA_Camt_Exception $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    /** Minimal ZIP writer for the tests (stored = 0 or deflated = 8). */
    private function zip(array $files): string {
        $data = '';
        $cd = '';
        foreach ($files as $name => [$content, $method]) {
            $comp = $method === 8 ? gzdeflate($content) : $content;
            $crc = crc32($content);
            $off = strlen($data);
            $data .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, 0, 0, $crc, strlen($comp), strlen($content), strlen($name), 0) . $name . $comp;
            $cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, 0, 0, $crc, strlen($comp), strlen($content), strlen($name), 0, 0, 0, 0, 0, $off) . $name;
        }
        return $data . $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($cd), strlen($data), 0);
    }

    public function testZipWithSeveralXmlFiles(): void {
        $a = (string) file_get_contents(self::DIR . 'szenarien_053_v02.xml');
        $b = (string) file_get_contents(self::DIR . 'einfach_053_v08.xml');
        $zip = $this->zip(['2027-01/auszug1.xml' => [$a, 8], 'auszug2.XML' => [$b, 0], 'liesmich.txt' => ['x', 0], '__MACOSX/._a.xml' => ['x', 0]]);
        $files = SWPA_Zip::xmlFiles($zip);
        $this->assertSame(['auszug1.xml', 'auszug2.XML'], array_keys($files));
        $this->assertSame($a, $files['auszug1.xml']);
        $tmp = tempnam(sys_get_temp_dir(), 'swpa');
        file_put_contents($tmp, $zip);
        $src = SWPA_Camt_Source::fromFile($tmp, 'auszuege.zip');
        unlink($tmp);
        $this->assertCount(18, $src->transactions());
        $this->assertSame(2, $src->skipped()['debit']);
        $this->assertSame('auszuege.zip', $src->label());
        $this->assertInstanceOf(SWPA_Payment_Source::class, $src);
    }

    public function testBrokenZipIsRefused(): void {
        $zip = $this->zip(['a.xml' => [str_repeat('<x/>', 100), 8]]);
        $pos = strpos($zip, 'a.xml') + 5;
        $zip[$pos + 3] = chr(ord($zip[$pos + 3]) ^ 0xFF);   // flip a byte of the compressed data
        $this->expectException(SWPA_Camt_Exception::class);
        SWPA_Zip::xmlFiles($zip);
    }

    public function testZipWithoutXml(): void {
        $this->expectException(SWPA_Camt_Exception::class);
        SWPA_Zip::xmlFiles($this->zip(['a.txt' => ['x', 0]]));
    }

    public function testOtherFilesAreRefused(): void {
        $tmp = tempnam(sys_get_temp_dir(), 'swpa');
        file_put_contents($tmp, "Datum;Betrag\n01.01.2027;40,00\n");
        try {
            $this->expectException(SWPA_Camt_Exception::class);
            SWPA_Camt_Source::fromFile($tmp, 'umsaetze.csv');
        } finally {
            unlink($tmp);
        }
    }
}
