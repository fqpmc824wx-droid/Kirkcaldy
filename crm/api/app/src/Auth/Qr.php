<?php
declare(strict_types=1);

namespace KD\Auth;

/**
 * Self-contained QR code generator (byte mode, error-correction level M,
 * versions 1–40, automatic mask choice) producing SVG. Written from the
 * ISO/IEC 18004 procedure as popularised by Project Nayuki's reference
 * implementation. No third-party code or requests: the TOTP QR is drawn on
 * our own server and shown as a data: image (CSP allows img-src data:).
 *
 *   $svg = Qr::svg('otpauth://totp/...');
 *   $uri = Qr::dataUri('otpauth://totp/...');
 */
final class Qr
{
    // Index [ecl][version]; ecl order L, M, Q, H. Version 0 unused.
    private const ECC_PER_BLOCK = [
        [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    ];
    private const NUM_BLOCKS = [
        [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
        [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81],
    ];
    private const ECL_M = 1;
    private const FORMAT_BITS = [1, 0, 3, 2]; // L, M, Q, H

    private int $version;
    private int $size;
    /** @var list<list<bool>> */
    private array $modules = [];
    /** @var list<list<bool>> */
    private array $isFunction = [];

    public static function svg(string $text, int $border = 4): string
    {
        $q = self::encode($text);
        $n = $q->size + $border * 2;
        $path = '';
        for ($y = 0; $y < $q->size; $y++) {
            for ($x = 0; $x < $q->size; $x++) {
                if ($q->modules[$y][$x]) {
                    $path .= 'M' . ($x + $border) . ',' . ($y + $border) . 'h1v1h-1z';
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" width="' . ($n * 6) . '" height="' . ($n * 6) . '" shape-rendering="crispEdges">'
            . '<rect width="100%" height="100%" fill="#E6EEE6"/><path d="' . $path . '" fill="#000000"/></svg>';
    }

    public static function dataUri(string $text): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode(self::svg($text));
    }

    /** @return list<list<bool>> the module matrix (tests render it to PNG and decode it) */
    public static function matrix(string $text): array
    {
        return self::encode($text)->modules;
    }

    private static function encode(string $data): self
    {
        $ecl = self::ECL_M;
        $len = strlen($data);
        $version = 0;
        for ($v = 1; $v <= 40; $v++) {
            $ccBits = $v <= 9 ? 8 : 16;
            $used = 4 + $ccBits + $len * 8;
            if ($used <= self::numDataCodewords($v, $ecl) * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new \InvalidArgumentException('Too long for a QR code');
        }
        $bits = [];
        $append = static function (int $val, int $n) use (&$bits): void {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $append(0x4, 4); // byte mode
        $append($len, $version <= 9 ? 8 : 16);
        for ($i = 0; $i < $len; $i++) {
            $append(ord($data[$i]), 8);
        }
        $cap = self::numDataCodewords($version, $ecl) * 8;
        $append(0, min(4, $cap - count($bits)));
        $append(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $cap; $pad ^= 0xEC ^ 0x11) {
            $append($pad, 8);
        }
        $codewords = array_fill(0, intdiv(count($bits), 8), 0);
        foreach ($bits as $i => $b) {
            $codewords[$i >> 3] |= $b << (7 - ($i & 7));
        }

        $q = new self();
        $q->version = $version;
        $q->size = $version * 4 + 17;
        $q->modules = array_fill(0, $q->size, array_fill(0, $q->size, false));
        $q->isFunction = $q->modules;
        $q->drawFunctionPatterns($ecl);
        $all = self::addEccAndInterleave($codewords, $version, $ecl);
        $q->drawCodewords($all);

        $best = 0;
        $minPenalty = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $q->applyMask($m);
            $q->drawFormatBits($ecl, $m);
            $p = $q->penalty();
            if ($p < $minPenalty) {
                $best = $m;
                $minPenalty = $p;
            }
            $q->applyMask($m); // undo (XOR)
        }
        $q->applyMask($best);
        $q->drawFormatBits($ecl, $best);
        return $q;
    }

    private function setFn(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFunctionPatterns(int $ecl): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->setFn(6, $i, $i % 2 === 0);
            $this->setFn($i, 6, $i % 2 === 0);
        }
        $this->drawFinder(3, 3);
        $this->drawFinder($this->size - 4, 3);
        $this->drawFinder(3, $this->size - 4);
        $pos = $this->alignmentPositions();
        $n = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                $this->drawAlignment($pos[$i], $pos[$j]);
            }
        }
        $this->drawFormatBits($ecl, 0);
        $this->drawVersion();
    }

    private function drawFinder(int $x, int $y): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $xx = $x + $dx;
                $yy = $y + $dy;
                if ($xx >= 0 && $xx < $this->size && $yy >= 0 && $yy < $this->size) {
                    $this->setFn($xx, $yy, $dist !== 2 && $dist !== 4);
                }
            }
        }
    }

    private function drawAlignment(int $x, int $y): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->setFn($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
    }

    private function drawFormatBits(int $ecl, int $mask): void
    {
        $data = (self::FORMAT_BITS[$ecl] << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = static fn(int $i): bool => (($bits >> $i) & 1) !== 0;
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
            $this->setFn($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFn(8, $this->size - 15 + $i, $bit($i));
        }
        $this->setFn(8, $this->size - 8, true);
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = ($this->version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $b = (($bits >> $i) & 1) !== 0;
            $a = $this->size - 11 + $i % 3;
            $c = intdiv($i, 3);
            $this->setFn($a, $c, $b);
            $this->setFn($c, $a, $b);
        }
    }

    /** @return list<int> */
    private function alignmentPositions(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $num = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 8 + $num * 3 + 5, $num * 4 - 4) * 2;
        $result = [6];
        for ($pos = $this->size - 7; count($result) < $num; $pos -= $step) {
            array_splice($result, 1, 0, [$pos]);
        }
        return $result;
    }

    private static function numRawDataModules(int $ver): int
    {
        $r = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $num = intdiv($ver, 7) + 2;
            $r -= (25 * $num - 10) * $num - 55;
            if ($ver >= 7) {
                $r -= 36;
            }
        }
        return $r;
    }

    private static function numDataCodewords(int $ver, int $ecl): int
    {
        return intdiv(self::numRawDataModules($ver), 8) - self::ECC_PER_BLOCK[$ecl][$ver] * self::NUM_BLOCKS[$ecl][$ver];
    }

    /** @param list<int> $data @return list<int> */
    private static function addEccAndInterleave(array $data, int $ver, int $ecl): array
    {
        $numBlocks = self::NUM_BLOCKS[$ecl][$ver];
        $eccLen = self::ECC_PER_BLOCK[$ecl][$ver];
        $raw = intdiv(self::numRawDataModules($ver), 8);
        $numShort = $numBlocks - $raw % $numBlocks;
        $shortLen = intdiv($raw, $numBlocks);
        $div = self::rsDivisor($eccLen);
        $blocks = [];
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $n = $shortLen - $eccLen + ($i < $numShort ? 0 : 1);
            $dat = array_slice($data, $k, $n);
            $k += $n;
            $ecc = self::rsRemainder($dat, $div);
            if ($i < $numShort) {
                $dat[] = 0;
            }
            $blocks[] = array_merge($dat, $ecc);
        }
        $out = [];
        $blen = count($blocks[0]);
        for ($i = 0; $i < $blen; $i++) {
            foreach ($blocks as $j => $b) {
                if ($i !== $shortLen - $eccLen || $j >= $numShort) {
                    $out[] = $b[$i];
                }
            }
        }
        return $out;
    }

    /** @return list<int> */
    private static function rsDivisor(int $degree): array
    {
        $r = array_fill(0, $degree, 0);
        $r[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $r[$j] = self::gfMul($r[$j], $root);
                if ($j + 1 < $degree) {
                    $r[$j] ^= $r[$j + 1];
                }
            }
            $root = self::gfMul($root, 0x02);
        }
        return $r;
    }

    /** @param list<int> $data @param list<int> $div @return list<int> */
    private static function rsRemainder(array $data, array $div): array
    {
        $r = array_fill(0, count($div), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($r);
            $r[] = 0;
            foreach ($div as $i => $coef) {
                $r[$i] ^= self::gfMul($coef, $factor);
            }
        }
        return $r;
    }

    private static function gfMul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z & 0xFF;
    }

    /** @param list<int> $data */
    private function drawCodewords(array $data): void
    {
        $i = 0;
        $total = count($data) * 8;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $this->size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vert : $vert;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) !== 0;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    7 => ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0,
                };
                if ($invert && !$this->isFunction[$y][$x]) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /** ISO 18004 penalty rules N1–N4 (N3 by direct pattern scan). */
    private function penalty(): int
    {
        $s = $this->size;
        $m = $this->modules;
        $p = 0;
        // N1: runs of 5+ same colour in rows and columns.
        for ($a = 0; $a < $s; $a++) {
            foreach ([true, false] as $rows) {
                $run = 1;
                for ($b = 1; $b < $s; $b++) {
                    $cur = $rows ? $m[$a][$b] : $m[$b][$a];
                    $prev = $rows ? $m[$a][$b - 1] : $m[$b - 1][$a];
                    if ($cur === $prev) {
                        $run++;
                    } else {
                        if ($run >= 5) {
                            $p += 3 + ($run - 5);
                        }
                        $run = 1;
                    }
                }
                if ($run >= 5) {
                    $p += 3 + ($run - 5);
                }
            }
        }
        // N2: 2x2 blocks.
        for ($y = 0; $y < $s - 1; $y++) {
            for ($x = 0; $x < $s - 1; $x++) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                    $p += 3;
                }
            }
        }
        // N3: finder-like 1011101 with 4 light modules on one side.
        $pat1 = [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0];
        $pat2 = [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1];
        for ($a = 0; $a < $s; $a++) {
            for ($b = 0; $b <= $s - 11; $b++) {
                foreach ([true, false] as $rows) {
                    $ok1 = true;
                    $ok2 = true;
                    for ($k = 0; $k < 11; $k++) {
                        $v = ($rows ? $m[$a][$b + $k] : $m[$b + $k][$a]) ? 1 : 0;
                        if ($v !== $pat1[$k]) {
                            $ok1 = false;
                        }
                        if ($v !== $pat2[$k]) {
                            $ok2 = false;
                        }
                        if (!$ok1 && !$ok2) {
                            break;
                        }
                    }
                    if ($ok1) {
                        $p += 40;
                    }
                    if ($ok2) {
                        $p += 40;
                    }
                }
            }
        }
        // N4: balance of dark modules.
        $dark = 0;
        foreach ($m as $row) {
            foreach ($row as $c) {
                $dark += $c ? 1 : 0;
            }
        }
        $total = $s * $s;
        $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;
        return $p + max(0, $k) * 10;
    }
}
