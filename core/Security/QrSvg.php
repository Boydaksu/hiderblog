<?php

declare(strict_types=1);

namespace Core\Security;

use InvalidArgumentException;

/**
 * Pure PHP zero-dependency ISO/IEC 18004 QR Code (ECC Level L, Versions 1-10, Byte mode)
 * rendering local inline SVG without ever sending secrets to external QR APIs.
 */
final class QrSvg
{
    /**
     * Version parameters for ECC Level L:
     * [totalCodewords, eccPerBlock, blocksGroup1, dataCwGroup1, blocksGroup2, dataCwGroup2, alignmentPositions]
     *
     * @var array<int, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: list<int>}>
     */
    private const array VERSIONS_L = [
        1 => [26, 7, 1, 19, 0, 0, []],
        2 => [44, 10, 1, 34, 0, 0, [6, 18]],
        3 => [70, 15, 1, 55, 0, 0, [6, 22]],
        4 => [100, 20, 1, 80, 0, 0, [6, 26]],
        5 => [134, 26, 1, 108, 0, 0, [6, 30]],
        6 => [172, 18, 2, 68, 0, 0, [6, 34]],
        7 => [196, 20, 2, 78, 0, 0, [6, 22, 38]],
        8 => [242, 24, 2, 97, 0, 0, [6, 24, 42]],
        9 => [292, 30, 2, 116, 0, 0, [6, 26, 46]],
        10 => [346, 18, 2, 68, 2, 69, [6, 28, 50]],
    ];

    /**
     * Generates a scannable local SVG QR code for the given payload string.
     */
    public static function render(string $payload, int $pixelSize = 220, int $quietZone = 4): string
    {
        $matrix = self::encodeMatrix($payload);
        $dim = count($matrix);
        $total = $dim + ($quietZone * 2);

        $pathParts = [];
        for ($y = 0; $y < $dim; $y++) {
            for ($x = 0; $x < $dim; $x++) {
                if ($matrix[$y][$x] === 1) {
                    $px = $x + $quietZone;
                    $py = $y + $quietZone;
                    $pathParts[] = "M{$px},{$py}h1v1h-1z";
                }
            }
        }

        $d = implode('', $pathParts);

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="2FA QR Kodu" shape-rendering="crispEdges">'
            . '<rect width="%d" height="%d" fill="#ffffff"/>'
            . '<path d="%s" fill="#0f172a"/>'
            . '</svg>',
            $pixelSize,
            $pixelSize,
            $total,
            $total,
            $total,
            $total,
            $d,
        );
    }

    /**
     * Encodes the payload into a 2D QR module matrix (0 = light, 1 = dark).
     *
     * @return list<list<int>>
     */
    public static function encodeMatrix(string $payload): array
    {
        $bytesLen = strlen($payload);
        $version = self::selectVersion($bytesLen);
        [$totalCw, $eccPerBlock, $b1, $d1, $b2, $d2, $align] = self::VERSIONS_L[$version];
        $totalDataCw = ($b1 * $d1) + ($b2 * $d2);

        // 1. Build bit stream (Byte mode indicator 0100 + length + data + terminator + pad codewords)
        $bits = [];
        self::appendBits($bits, 0b0100, 4);
        self::appendBits($bits, $bytesLen, $version <= 9 ? 8 : 16);
        for ($i = 0; $i < $bytesLen; $i++) {
            self::appendBits($bits, ord($payload[$i]), 8);
        }

        $maxBits = $totalDataCw * 8;
        $terminatorLen = min(4, $maxBits - count($bits));
        self::appendBits($bits, 0, $terminatorLen);
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $dataCodewords = [];
        $bitCount = count($bits);
        for ($i = 0; $i < $bitCount; $i += 8) {
            $byte = 0;
            for ($b = 0; $b < 8; $b++) {
                $byte = ($byte << 1) | $bits[$i + $b];
            }
            $dataCodewords[] = $byte;
        }

        $padBytes = [0xEC, 0x11];
        $padIdx = 0;
        while (count($dataCodewords) < $totalDataCw) {
            $dataCodewords[] = $padBytes[$padIdx % 2];
            $padIdx++;
        }

        // 2. Split into Reed-Solomon blocks & interleave codewords
        $dataBlocks = [];
        $eccBlocks = [];
        $offset = 0;
        $rsGen = self::rsGenerator($eccPerBlock);

        for ($i = 0; $i < $b1; $i++) {
            $block = array_slice($dataCodewords, $offset, $d1);
            $offset += $d1;
            $dataBlocks[] = $block;
            $eccBlocks[] = self::rsComputeEcc($block, $rsGen);
        }
        for ($i = 0; $i < $b2; $i++) {
            $block = array_slice($dataCodewords, $offset, $d2);
            $offset += $d2;
            $dataBlocks[] = $block;
            $eccBlocks[] = self::rsComputeEcc($block, $rsGen);
        }

        $finalCodewords = [];
        $maxDataLen = max($d1, $d2);
        for ($col = 0; $col < $maxDataLen; $col++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$col])) {
                    $finalCodewords[] = $block[$col];
                }
            }
        }
        for ($col = 0; $col < $eccPerBlock; $col++) {
            foreach ($eccBlocks as $ecc) {
                $finalCodewords[] = $ecc[$col];
            }
        }

        // 3. Place function patterns on matrix
        $size = ($version * 4) + 17;
        $matrix = array_fill(0, $size, array_fill(0, $size, 0));
        $isFunction = array_fill(0, $size, array_fill(0, $size, false));

        self::drawFinder($matrix, $isFunction, 0, 0);
        self::drawFinder($matrix, $isFunction, $size - 7, 0);
        self::drawFinder($matrix, $isFunction, 0, $size - 7);
        self::drawTiming($matrix, $isFunction, $size);
        self::drawAlignments($matrix, $isFunction, $align, $size);
        self::reserveFormatAndVersion($matrix, $isFunction, $version, $size);

        // 4. Place data bits in zig-zag columns
        self::drawCodewords($matrix, $isFunction, $finalCodewords, $size);

        // 5. Evaluate all 8 mask patterns and select the lowest-penalty mask
        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        $bestMatrix = $matrix;

        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = self::applyMask($matrix, $isFunction, $mask, $size);
            self::drawFormatBits($candidate, $mask, $size);
            if ($version >= 7) {
                self::drawVersionBits($candidate, $version, $size);
            }
            $penalty = self::penaltyScore($candidate, $size);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestMask = $mask;
                $bestMatrix = $candidate;
            }
        }

        unset($bestMask);

        return $bestMatrix;
    }

    private static function selectVersion(int $byteLength): int
    {
        foreach (self::VERSIONS_L as $ver => [, , $b1, $d1, $b2, $d2]) {
            $capacityBytes = ($b1 * $d1) + ($b2 * $d2);
            $headerBits = 4 + ($ver <= 9 ? 8 : 16);
            $usableBytes = intdiv(($capacityBytes * 8) - $headerBits, 8);
            if ($byteLength <= $usableBytes) {
                return $ver;
            }
        }

        throw new InvalidArgumentException(sprintf('QR payload too long (%d bytes; max 271 bytes).', $byteLength));
    }

    /**
     * @param list<int> $bits
     */
    private static function appendBits(array &$bits, int $val, int $len): void
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    private static function gfMul(int $a, int $b): int
    {
        $res = 0;
        for ($i = 0; $i < 8; $i++) {
            if (($b & 1) !== 0) {
                $res ^= $a;
            }
            $hiBit = $a & 0x80;
            $a = ($a << 1) & 0xFF;
            if ($hiBit !== 0) {
                $a ^= 0x1D;
            }
            $b >>= 1;
        }

        return $res;
    }

    /**
     * @return list<int>
     */
    private static function rsGenerator(int $degree): array
    {
        $poly = [1];
        $root = 1;

        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($poly) + 1, 0);
            foreach ($poly as $j => $coef) {
                $next[$j] ^= $coef;
                $next[$j + 1] ^= self::gfMul($coef, $root);
            }
            $poly = $next;
            $root = self::gfMul($root, 2);
        }

        return $poly;
    }

    /**
     * @param list<int> $data
     * @param list<int> $generator
     * @return list<int>
     */
    private static function rsComputeEcc(array $data, array $generator): array
    {
        $eccLen = count($generator) - 1;
        $rem = array_fill(0, $eccLen, 0);

        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($rem);
            $rem[] = 0;
            for ($j = 0; $j < $eccLen; $j++) {
                $rem[$j] ^= self::gfMul($generator[$j + 1], $factor);
            }
        }

        return $rem;
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $isFunc
     */
    private static function drawFinder(array &$matrix, array &$isFunc, int $ox, int $oy): void
    {
        $size = count($matrix);
        for ($dy = -1; $dy <= 7; $dy++) {
            for ($dx = -1; $dx <= 7; $dx++) {
                $x = $ox + $dx;
                $y = $oy + $dy;
                if ($x < 0 || $x >= $size || $y < 0 || $y >= $size) {
                    continue;
                }
                $inOuter = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6;
                $isDark = $inOuter && (
                    $dx === 0 || $dx === 6 || $dy === 0 || $dy === 6
                    || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4)
                );
                $matrix[$y][$x] = $isDark ? 1 : 0;
                $isFunc[$y][$x] = true;
            }
        }
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $isFunc
     */
    private static function drawTiming(array &$matrix, array &$isFunc, int $size): void
    {
        for ($i = 8; $i < $size - 8; $i++) {
            $bit = ($i % 2 === 0) ? 1 : 0;
            $matrix[6][$i] = $bit;
            $isFunc[6][$i] = true;
            $matrix[$i][6] = $bit;
            $isFunc[$i][6] = true;
        }
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $isFunc
     * @param list<int> $positions
     */
    private static function drawAlignments(array &$matrix, array &$isFunc, array $positions, int $size): void
    {
        foreach ($positions as $cy) {
            foreach ($positions as $cx) {
                if ($isFunc[$cy][$cx]) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $x = $cx + $dx;
                        $y = $cy + $dy;
                        if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                            $dist = max(abs($dx), abs($dy));
                            $matrix[$y][$x] = ($dist === 2 || $dist === 0) ? 1 : 0;
                            $isFunc[$y][$x] = true;
                        }
                    }
                }
            }
        }
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $isFunc
     */
    private static function reserveFormatAndVersion(array &$matrix, array &$isFunc, int $version, int $size): void
    {
        // Format information areas
        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                $isFunc[8][$i] = true;
                $isFunc[$i][8] = true;
            }
        }
        for ($i = 0; $i < 8; $i++) {
            $isFunc[8][$size - 1 - $i] = true;
        }
        for ($i = 0; $i < 7; $i++) {
            $isFunc[$size - 1 - $i][8] = true;
        }

        // Dark module always set at (8, 4*version + 9)
        $matrix[$size - 8][8] = 1;
        $isFunc[$size - 8][8] = true;

        // Version information areas (V7+)
        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $isFunc[$i][$size - 11 + $j] = true;
                    $isFunc[$size - 11 + $j][$i] = true;
                }
            }
        }
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $isFunc
     * @param list<int> $codewords
     */
    private static function drawCodewords(array &$matrix, array $isFunc, array $codewords, int $size): void
    {
        $bitIdx = 0;
        $totalBits = count($codewords) * 8;
        $upward = true;

        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }

            for ($vert = 0; $vert < $size; $vert++) {
                $y = $upward ? ($size - 1 - $vert) : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if ($isFunc[$y][$x]) {
                        continue;
                    }
                    $dark = 0;
                    if ($bitIdx < $totalBits) {
                        $dark = ($codewords[$bitIdx >> 3] >> (7 - ($bitIdx & 7))) & 1;
                        $bitIdx++;
                    }
                    $matrix[$y][$x] = $dark;
                }
            }
            $upward = !$upward;
        }
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $isFunc
     * @return list<list<int>>
     */
    private static function applyMask(array $matrix, array $isFunc, int $mask, int $size): array
    {
        $out = $matrix;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($isFunc[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => (($x + $y) % 2) === 0,
                    1 => ($y % 2) === 0,
                    2 => ($x % 3) === 0,
                    3 => (($x + $y) % 3) === 0,
                    4 => ((intdiv($y, 2) + intdiv($x, 3)) % 2) === 0,
                    5 => ((($x * $y) % 2) + (($x * $y) % 3)) === 0,
                    6 => (((($x * $y) % 2) + (($x * $y) % 3)) % 2) === 0,
                    default => (((($x + $y) % 2) + (($x * $y) % 3)) % 2) === 0,
                };
                if ($invert) {
                    $out[$y][$x] ^= 1;
                }
            }
        }

        return $out;
    }

    /**
     * Writes BCH(15,5) format bits for ECC Level L (01) + mask pattern.
     *
     * @param list<list<int>> $matrix
     */
    private static function drawFormatBits(array &$matrix, int $mask, int $size): void
    {
        // ECC Level L = 01
        $data = (0b01 << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        // Around top-left finder
        for ($i = 0; $i <= 5; $i++) {
            $matrix[$i][8] = ($bits >> $i) & 1;
        }
        $matrix[7][8] = ($bits >> 6) & 1;
        $matrix[8][8] = ($bits >> 7) & 1;
        $matrix[8][7] = ($bits >> 8) & 1;
        for ($i = 9; $i < 15; $i++) {
            $matrix[8][14 - $i] = ($bits >> $i) & 1;
        }

        // Around bottom-left & top-right finders
        for ($i = 0; $i < 8; $i++) {
            $matrix[8][$size - 1 - $i] = ($bits >> $i) & 1;
        }
        for ($i = 8; $i < 15; $i++) {
            $matrix[$size - 15 + $i][8] = ($bits >> $i) & 1;
        }
    }

    /**
     * Writes BCH(18,6) version information bits for Version 7+.
     *
     * @param list<list<int>> $matrix
     */
    private static function drawVersionBits(array &$matrix, int $version, int $size): void
    {
        $rem = $version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 11) & 1) * 0x1F25);
        }
        $bits = ($version << 12) | $rem;

        for ($i = 0; $i < 18; $i++) {
            $bit = ($bits >> $i) & 1;
            $a = $size - 11 + ($i % 3);
            $b = intdiv($i, 3);
            $matrix[$b][$a] = $bit;
            $matrix[$a][$b] = $bit;
        }
    }

    /**
     * Computes QR penalty score (runs + 2x2 blocks + balance) to pick optimal mask.
     *
     * @param list<list<int>> $matrix
     */
    private static function penaltyScore(array $matrix, int $size): int
    {
        $score = 0;

        // Horizontal & vertical runs of >= 5 identical modules
        for ($y = 0; $y < $size; $y++) {
            $runH = 1;
            $runV = 1;
            for ($x = 1; $x < $size; $x++) {
                if ($matrix[$y][$x] === $matrix[$y][$x - 1]) {
                    $runH++;
                } else {
                    if ($runH >= 5) $score += $runH - 2;
                    $runH = 1;
                }
                if ($matrix[$x][$y] === $matrix[$x - 1][$y]) {
                    $runV++;
                } else {
                    if ($runV >= 5) $score += $runV - 2;
                    $runV = 1;
                }
            }
            if ($runH >= 5) $score += $runH - 2;
            if ($runV >= 5) $score += $runV - 2;
        }

        // 2x2 identical blocks
        $darkCount = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $darkCount += $matrix[$y][$x];
                if ($y < $size - 1 && $x < $size - 1) {
                    $c = $matrix[$y][$x];
                    if ($c === $matrix[$y][$x + 1] && $c === $matrix[$y + 1][$x] && $c === $matrix[$y + 1][$x + 1]) {
                        $score += 3;
                    }
                }
            }
        }

        // Dark/light balance penalty
        $total = $size * $size;
        $percent = ($darkCount * 100) / $total;
        $score += (int) (abs($percent - 50) / 5) * 10;

        return $score;
    }
}
