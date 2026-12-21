<?php
/*
 * Minimal QR code encoder: model 2, byte mode, error correction level M, versions 1-13 (up to 331 bytes, the EPC GiroCode
 * maximum). Pure PHP without WordPress or extensions (PNG uses zlib's gzcompress). Algorithm after ISO/IEC 18004.
 */

defined('ABSPATH') || defined('SWPA_TESTING') || exit;

final class SWPA_QR {
    /** Level M per version: [EC codewords per block, blocks in group 1, data codewords per block g1, blocks g2, data codewords g2]. */
    private const BLOCKS_M = [
        1 => [10, 1, 16, 0, 0], 2 => [16, 1, 28, 0, 0], 3 => [26, 1, 44, 0, 0], 4 => [18, 2, 32, 0, 0],
        5 => [24, 2, 43, 0, 0], 6 => [16, 4, 27, 0, 0], 7 => [18, 4, 31, 0, 0], 8 => [22, 2, 38, 2, 39],
        9 => [22, 3, 36, 2, 37], 10 => [26, 4, 43, 1, 44], 11 => [30, 1, 50, 4, 51], 12 => [22, 6, 36, 2, 37],
        13 => [22, 8, 37, 1, 38],
    ];
    /** Centre coordinates of the alignment patterns per version. */
    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38],
        8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50], 11 => [6, 30, 54], 12 => [6, 32, 58], 13 => [6, 34, 62]];

    public const MAX_BYTES = 331;

    /** @var bool[][] modules[y][x], true = dark */
    public array $modules = [];
    public int $size = 0;
    public int $version = 0;
    public int $mask = 0;
    /** @var bool[][] */
    private array $fn = [];
    private static array $exp = [];
    private static array $log = [];

    /** Encode bytes (e.g. a UTF-8 string). Throws InvalidArgumentException when the data is too long. $mask: only for tests. */
    public function __construct(string $data, ?int $mask = null) {
        $len = strlen($data);
        $version = 0;
        foreach (self::BLOCKS_M as $v => $b) {
            $capBits = ($b[1] * $b[2] + $b[3] * $b[4]) * 8;
            if (4 + ($v <= 9 ? 8 : 16) + 8 * $len <= $capBits) {
                $version = $v;
                break;
            }
        }
        if (!$version) {
            throw new InvalidArgumentException('QR data too long');
        }
        $this->version = $version;
        $this->size = 17 + 4 * $version;
        $codewords = $this->codewords($data);
        $this->drawFunctionPatterns();
        $this->drawCodewords($codewords);
        // choose the mask with the lowest penalty
        $best = -1;
        $bestScore = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            if ($mask !== null && $m !== $mask) {
                continue;
            }
            $this->applyMask($m);
            $this->drawFormatBits($m);
            $score = $this->penalty();
            if ($score < $bestScore) {
                $best = $m;
                $bestScore = $score;
            }
            $this->applyMask($m);   // XOR again = undo
        }
        $this->mask = $best;
        $this->applyMask($best);
        $this->drawFormatBits($best);
    }

    /* ---------- data codewords with error correction ---------- */

    private function codewords(string $data): array {
        [$ec, $n1, $d1, $n2, $d2] = self::BLOCKS_M[$this->version];
        $dataCw = $n1 * $d1 + $n2 * $d2;
        $bits = [];
        $put = function (int $val, int $n) use (&$bits) {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $put(0b0100, 4);                                   // byte mode
        $put(strlen($data), $this->version <= 9 ? 8 : 16);  // character count
        foreach (str_split($data) as $ch) {
            $put(ord($ch), 8);
        }
        $cap = $dataCw * 8;
        $put(0, min(4, $cap - count($bits)));              // terminator
        while (count($bits) % 8) {
            $bits[] = 0;
        }
        $bytes = [];
        foreach (array_chunk($bits, 8) as $byte) {
            $bytes[] = bindec(implode('', $byte));
        }
        for ($pad = 0xEC; count($bytes) < $dataCw; $pad ^= 0xEC ^ 0x11) {
            $bytes[] = $pad;
        }
        // split into blocks, add Reed-Solomon codewords, interleave
        $blocks = [];
        $ecBlocks = [];
        $gen = self::rsGenerator($ec);
        $pos = 0;
        foreach ([[$n1, $d1], [$n2, $d2]] as [$n, $d]) {
            for ($i = 0; $i < $n; $i++) {
                $blk = array_slice($bytes, $pos, $d);
                $pos += $d;
                $blocks[] = $blk;
                $ecBlocks[] = self::rsRemainder($blk, $gen);
            }
        }
        $out = [];
        $max = max($d1, $d2);
        for ($i = 0; $i < $max; $i++) {
            foreach ($blocks as $blk) {
                if ($i < count($blk)) {
                    $out[] = $blk[$i];
                }
            }
        }
        for ($i = 0; $i < $ec; $i++) {
            foreach ($ecBlocks as $blk) {
                $out[] = $blk[$i];
            }
        }
        return $out;
    }

    private static function gf(): void {
        if (self::$exp) {
            return;
        }
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
    }

    private static function mul(int $a, int $b): int {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        self::gf();
        return self::$exp[(self::$log[$a] + self::$log[$b]) % 255];
    }

    /** Generator polynomial of degree $n, highest coefficient first (leading 1 included). */
    private static function rsGenerator(int $n): array {
        self::gf();
        $g = [1];
        for ($i = 0; $i < $n; $i++) {
            $ng = array_fill(0, count($g) + 1, 0);
            foreach ($g as $j => $c) {
                $ng[$j] ^= $c;
                $ng[$j + 1] ^= self::mul($c, self::$exp[$i]);
            }
            $g = $ng;
        }
        return $g;
    }

    private static function rsRemainder(array $data, array $gen): array {
        $n = count($gen) - 1;
        $res = array_fill(0, $n, 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($res);
            $res[] = 0;
            for ($i = 0; $i < $n; $i++) {
                $res[$i] ^= self::mul($gen[$i + 1], $factor);
            }
        }
        return $res;
    }

    /* ---------- matrix ---------- */

    private function setFn(int $x, int $y, bool $dark): void {
        $this->modules[$y][$x] = $dark;
        $this->fn[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void {
        $s = $this->size;
        $this->modules = array_fill(0, $s, array_fill(0, $s, false));
        $this->fn = array_fill(0, $s, array_fill(0, $s, false));
        for ($i = 0; $i < $s; $i++) {           // timing patterns
            $this->setFn(6, $i, $i % 2 === 0);
            $this->setFn($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$s - 4, 3], [3, $s - 4]] as [$cx, $cy]) {   // finder patterns with separators
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $s && $y >= 0 && $y < $s) {
                        $d = max(abs($dx), abs($dy));
                        $this->setFn($x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $al = self::ALIGN[$this->version];
        $n = count($al);
        foreach ($al as $i => $cx) {
            foreach ($al as $j => $cy) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;   // overlaps a finder pattern
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->setFn($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormatBits(0);   // reserve the format areas (real bits are drawn after masking)
        if ($this->version >= 7) {
            $rem = $this->version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = $this->version << 12 | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $s - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->setFn($a, $b, $bit);
                $this->setFn($b, $a, $bit);
            }
        }
    }

    private function drawFormatBits(int $mask): void {
        $data = (0 << 3) | $mask;   // level M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = ($data << 10 | $rem) ^ 0x5412;
        $bit = fn(int $i) => (($bits >> $i) & 1) === 1;
        $s = $this->size;
        for ($i = 0; $i <= 5; $i++) {
            $this->setFn(8, $i, $bit($i));
        }
        $this->setFn(8, 7, $bit(6));
        $this->setFn(8, 8, $bit(7));
        $this->setFn(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFn(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->setFn($s - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFn(8, $s - 15 + $i, $bit($i));
        }
        $this->setFn(8, $s - 8, true);   // dark module
    }

    private function drawCodewords(array $cw): void {
        $s = $this->size;
        $total = count($cw) * 8;
        $i = 0;
        for ($right = $s - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $s; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $up = (($right + 1) & 2) === 0;
                    $y = $up ? $s - 1 - $vert : $vert;
                    if (!$this->fn[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($cw[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
        if ($i !== $total) {
            throw new LogicException('QR codeword count does not fit the matrix');
        }
    }

    private function applyMask(int $m): void {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->fn[$y][$x]) {
                    continue;
                }
                $inv = match ($m) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($inv) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /** Penalty score (ISO 18004 rules 1-4) to pick the mask. */
    private function penalty(): int {
        $s = $this->size;
        $m = $this->modules;
        $p = 0;
        $lines = [];
        for ($i = 0; $i < $s; $i++) {
            $lines[] = $m[$i];
            $lines[] = array_column($m, $i);
        }
        $pat1 = '10111010000';
        $pat2 = '00001011101';
        foreach ($lines as $line) {
            $run = 1;
            for ($k = 1; $k <= $s; $k++) {
                if ($k < $s && $line[$k] === $line[$k - 1]) {
                    $run++;
                    continue;
                }
                if ($run >= 5) {
                    $p += 3 + ($run - 5);
                }
                $run = 1;
            }
            $str = implode('', array_map(fn($b) => $b ? '1' : '0', $line));
            $p += 40 * (substr_count($str, $pat1) + substr_count($str, $pat2));
        }
        $dark = 0;
        for ($y = 0; $y < $s; $y++) {
            for ($x = 0; $x < $s; $x++) {
                $dark += $m[$y][$x] ? 1 : 0;
                if ($x < $s - 1 && $y < $s - 1) {
                    $c = $m[$y][$x];
                    if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                        $p += 3;
                    }
                }
            }
        }
        $total = $s * $s;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        return $p + max(0, $k) * 10;
    }

    /* ---------- output ---------- */

    /** Dark runs per row: [[x, y, width], ...] in modules (for SVG and PDF). */
    public function runs(): array {
        $out = [];
        foreach ($this->modules as $y => $row) {
            $x = 0;
            while ($x < $this->size) {
                if (!$row[$x]) {
                    $x++;
                    continue;
                }
                $start = $x;
                while ($x < $this->size && $row[$x]) {
                    $x++;
                }
                $out[] = [$start, $y, $x - $start];
            }
        }
        return $out;
    }

    /** SVG with a white quiet zone of $quiet modules; $px = rendered width/height in pixels. */
    public function svg(int $px = 200, int $quiet = 4): string {
        $n = $this->size + 2 * $quiet;
        $d = '';
        foreach ($this->runs() as [$x, $y, $w]) {
            $d .= 'M' . ($x + $quiet) . ' ' . ($y + $quiet) . "h{$w}v1h-{$w}z";
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" width="' . $px . '" height="' . $px
            . '" shape-rendering="crispEdges" role="img"><rect width="' . $n . '" height="' . $n . '" fill="#fff"/><path fill="#000" d="' . $d . '"/></svg>';
    }

    /** PNG (8-bit grayscale), $scale pixels per module, white quiet zone of $quiet modules. */
    public function png(int $scale = 6, int $quiet = 4): string {
        $n = ($this->size + 2 * $quiet) * $scale;
        $raw = '';
        $white = str_repeat("\xFF", $quiet * $scale);
        $blank = "\x00" . str_repeat("\xFF", $n);
        for ($q = 0; $q < $quiet * $scale; $q++) {
            $raw .= $blank;
        }
        foreach ($this->modules as $row) {
            $line = "\x00" . $white;
            foreach ($row as $dark) {
                $line .= str_repeat($dark ? "\x00" : "\xFF", $scale);
            }
            $line .= $white;
            $raw .= str_repeat($line, $scale);
        }
        for ($q = 0; $q < $quiet * $scale; $q++) {
            $raw .= $blank;
        }
        $chunk = fn(string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $n, $n, 8, 0, 0, 0, 0))
            . $chunk('IDAT', gzcompress($raw, 9)) . $chunk('IEND', '');
    }
}
