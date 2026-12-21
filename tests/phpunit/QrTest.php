<?php
/* QR encoder: structure, format information, PNG/SVG output. Decoding with a real reader is in tests/girocode_test.py (zxing). */

use PHPUnit\Framework\TestCase;

final class QrTest extends TestCase {
    public function testVersionGrowsWithLengthUpToEpcMaximum(): void {
        $this->assertSame(1, (new SWPA_QR(str_repeat('a', 14)))->version);
        $this->assertSame(2, (new SWPA_QR(str_repeat('a', 15)))->version);
        $q = new SWPA_QR(str_repeat('a', 331));
        $this->assertSame(13, $q->version);
        $this->assertSame(17 + 4 * 13, $q->size);
    }

    public function testTooLongThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        new SWPA_QR(str_repeat('a', 332));
    }

    public function testFinderPatternsAndDarkModule(): void {
        $q = new SWPA_QR('BCD');
        $s = $q->size;
        foreach ([[0, 0], [$s - 7, 0], [0, $s - 7]] as [$x0, $y0]) {
            for ($i = 0; $i < 7; $i++) {
                $this->assertTrue($q->modules[$y0][$x0 + $i], 'top edge');
                $this->assertTrue($q->modules[$y0 + 6][$x0 + $i], 'bottom edge');
                $this->assertTrue($q->modules[$y0 + $i][$x0], 'left edge');
            }
            $this->assertFalse($q->modules[$y0 + 1][$x0 + 1], 'ring');
            $this->assertTrue($q->modules[$y0 + 3][$x0 + 3], 'centre');
        }
        $this->assertTrue($q->modules[$s - 8][8], 'dark module');
    }

    /** Read the 15 format bits (first copy) and check level M + chosen mask; both copies must be equal. */
    public function testFormatInformationForEveryMask(): void {
        for ($mask = 0; $mask < 8; $mask++) {
            $q = new SWPA_QR('GiroCode test ' . $mask, $mask);
            $this->assertSame($mask, $q->mask);
            $m = $q->modules;
            $s = $q->size;
            $a = [];
            for ($i = 0; $i <= 5; $i++) {
                $a[$i] = $m[$i][8];
            }
            $a[6] = $m[7][8];
            $a[7] = $m[8][8];
            $a[8] = $m[8][7];
            for ($i = 9; $i < 15; $i++) {
                $a[$i] = $m[8][14 - $i];
            }
            $b = [];
            for ($i = 0; $i < 8; $i++) {
                $b[$i] = $m[8][$s - 1 - $i];
            }
            for ($i = 8; $i < 15; $i++) {
                $b[$i] = $m[$s - 15 + $i][8];
            }
            $this->assertSame($a, $b, "both format copies, mask $mask");
            $bits = 0;
            foreach ($a as $i => $on) {
                $bits |= ($on ? 1 : 0) << $i;
            }
            $data = ($bits ^ 0x5412) >> 10;
            $this->assertSame(0, $data >> 3, 'level M');
            $this->assertSame($mask, $data & 7, 'mask');
        }
    }

    public function testPngMatchesMatrix(): void {
        $q = new SWPA_QR('BCD\n002\n1\nSCT');
        $scale = 3;
        $quiet = 4;
        $png = $q->png($scale, $quiet);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
        $n = ($q->size + 2 * $quiet) * $scale;
        $ihdr = unpack('Nw/Nh/Cdepth/Ctype', substr($png, 16, 10));
        $this->assertSame([$n, $n, 8, 0], [$ihdr['w'], $ihdr['h'], $ihdr['depth'], $ihdr['type']]);
        $pos = strpos($png, 'IDAT');
        $len = unpack('N', substr($png, $pos - 4, 4))[1];
        $raw = gzuncompress(substr($png, $pos + 4, $len));
        $this->assertSame($n * ($n + 1), strlen($raw));
        foreach ([[0, 0], [7, 0], [$q->size - 1, $q->size - 1], [10, 12]] as [$x, $y]) {
            $px = ($x + $quiet) * $scale + 1;
            $py = ($y + $quiet) * $scale + 1;
            $byte = ord($raw[$py * ($n + 1) + 1 + $px]);
            $this->assertSame($q->modules[$y][$x] ? 0 : 255, $byte, "pixel of module $x,$y");
        }
    }

    public function testSvgAndRunsCoverAllDarkModules(): void {
        $q = new SWPA_QR('svg');
        $dark = 0;
        foreach ($q->modules as $row) {
            $dark += count(array_filter($row));
        }
        $this->assertSame($dark, array_sum(array_column($q->runs(), 2)));
        $svg = $q->svg(180);
        $this->assertStringContainsString('viewBox="0 0 ' . ($q->size + 8) . ' ' . ($q->size + 8) . '"', $svg);
        $this->assertStringContainsString('width="180"', $svg);
        $this->assertSame(count($q->runs()), substr_count($svg, 'z'));
    }
}
