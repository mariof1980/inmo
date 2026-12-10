<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Codificador QR ISO/IEC 18004 puro en PHP (Modo Byte, Nivel L, Versiones 1 a 14).
 * Soporta hasta 458 bytes (las URLs QR de ARCA RG 4892 rondan 220-280 bytes).
 * Devuelve una matriz booleana NxN lista para dibujar en PDF vectorial o SVG.
 */
final class QrCodeEncoder
{
    // [version => [dataCodewords, ecPerBlock, g1Blocks, g1Data, g2Blocks, g2Data]] para nivel L
    private const VERSION_L = [
        1  => [19,  7,  1, 19, 0,  0],
        2  => [34,  10, 1, 34, 0,  0],
        3  => [55,  15, 1, 55, 0,  0],
        4  => [80,  20, 1, 80, 0,  0],
        5  => [108, 26, 1, 108, 0, 0],
        6  => [136, 18, 2, 68, 0,  0],
        7  => [156, 20, 2, 78, 0,  0],
        8  => [194, 24, 2, 97, 0,  0],
        9  => [232, 30, 2, 116, 0, 0],
        10 => [274, 18, 2, 68, 2, 69],
        11 => [324, 20, 4, 81, 0,  0],
        12 => [370, 24, 2, 92, 2, 93],
        13 => [428, 26, 4, 107, 0, 0],
        14 => [461, 30, 3, 115, 1, 116],
    ];

    // Posiciones de patrones de alineación por versión
    private const ALIGN_POS = [
        1  => [],
        2  => [6, 18],
        3  => [6, 22],
        4  => [6, 26],
        5  => [6, 30],
        6  => [6, 34],
        7  => [6, 22, 38],
        8  => [6, 24, 42],
        9  => [6, 26, 46],
        10 => [6, 28, 50],
        11 => [6, 30, 54],
        12 => [6, 32, 58],
        13 => [6, 34, 62],
        14 => [6, 26, 46, 66],
    ];

    // Bits de información de formato para Nivel L (01) y máscaras 0..7 (con BCH + XOR 0x5412)
    private const FORMAT_BITS_L = [
        0 => 0x77C4,
        1 => 0x72F3,
        2 => 0x7DAA,
        3 => 0x789D,
        4 => 0x662F,
        5 => 0x6318,
        6 => 0x6C41,
        7 => 0x6976,
    ];

    // Bits de información de versión (v >= 7) con BCH(18,6)
    private const VERSION_BITS = [
        7  => 0x07C94,
        8  => 0x085BC,
        9  => 0x09A99,
        10 => 0x0A4D3,
        11 => 0x0BBF6,
        12 => 0x0C762,
        13 => 0x0D847,
        14 => 0x0E60D,
    ];

    /** @return array<int, array<int, bool>> */
    public static function encode(string $text): array
    {
        $len = strlen($text);
        $version = 0;
        foreach (self::VERSION_L as $v => $spec) {
            $ccBits = $v >= 10 ? 16 : 8;
            $capacityBits = $spec[0] * 8;
            if (4 + $ccBits + $len * 8 <= $capacityBits) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new RuntimeException('El texto del QR supera la capacidad máxima soportada (458 bytes).');
        }

        $spec = self::VERSION_L[$version];
        [$totalData, $ecPerBlock, $g1Blocks, $g1Data, $g2Blocks, $g2Data] = $spec;

        // 1. Codificar bits en modo Byte (0100)
        $bits = [];
        self::pushBits($bits, 0b0100, 4);
        self::pushBits($bits, $len, $version >= 10 ? 16 : 8);
        for ($i = 0; $i < $len; $i++) {
            self::pushBits($bits, ord($text[$i]), 8);
        }

        $maxBits = $totalData * 8;
        $term = min(4, $maxBits - count($bits));
        for ($i = 0; $i < $term; $i++) {
            $bits[] = 0;
        }
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $dataBytes = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $b = 0;
            for ($j = 0; $j < 8; $j++) {
                $b = ($b << 1) | $bits[$i + $j];
            }
            $dataBytes[] = $b;
        }

        $pad = [0xEC, 0x11];
        $pIdx = 0;
        while (count($dataBytes) < $totalData) {
            $dataBytes[] = $pad[$pIdx % 2];
            $pIdx++;
        }

        // 2. Dividir en bloques y calcular Reed-Solomon
        $blocksData = [];
        $blocksEc = [];
        $offset = 0;
        $genPoly = self::rsGeneratorPoly($ecPerBlock);

        for ($b = 0; $b < $g1Blocks; $b++) {
            $chunk = array_slice($dataBytes, $offset, $g1Data);
            $offset += $g1Data;
            $blocksData[] = $chunk;
            $blocksEc[] = self::rsCompute($chunk, $genPoly);
        }
        for ($b = 0; $b < $g2Blocks; $b++) {
            $chunk = array_slice($dataBytes, $offset, $g2Data);
            $offset += $g2Data;
            $blocksData[] = $chunk;
            $blocksEc[] = self::rsCompute($chunk, $genPoly);
        }

        // 3. Intercalar codewords de datos y EC
        $finalBytes = [];
        $maxDataLen = max($g1Data, $g2Data);
        for ($i = 0; $i < $maxDataLen; $i++) {
            foreach ($blocksData as $bd) {
                if ($i < count($bd)) {
                    $finalBytes[] = $bd[$i];
                }
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            foreach ($blocksEc as $be) {
                $finalBytes[] = $be[$i];
            }
        }

        // 4. Construir matriz base con patrones fijos
        $size = 17 + 4 * $version;
        $matrix = array_fill(0, $size, array_fill(0, $size, false));
        $isFunc = array_fill(0, $size, array_fill(0, $size, false));

        self::drawFinder($matrix, $isFunc, 0, 0);
        self::drawFinder($matrix, $isFunc, $size - 7, 0);
        self::drawFinder($matrix, $isFunc, 0, $size - 7);

        // Timing patterns
        for ($i = 8; $i < $size - 8; $i++) {
            $v = ($i % 2 === 0);
            $matrix[6][$i] = $v;
            $isFunc[6][$i] = true;
            $matrix[$i][6] = $v;
            $isFunc[$i][6] = true;
        }

        // Alignment patterns
        $pos = self::ALIGN_POS[$version];
        foreach ($pos as $r) {
            foreach ($pos as $c) {
                if (($r === 6 && $c === 6) || ($r === 6 && $c === $size - 7) || ($r === $size - 7 && $c === 6)) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $dist = max(abs($dr), abs($dc));
                        $matrix[$r + $dr][$c + $dc] = ($dist !== 1);
                        $isFunc[$r + $dr][$c + $dc] = true;
                    }
                }
            }
        }

        // Dark module
        $matrix[4 * $version + 9][8] = true;
        $isFunc[4 * $version + 9][8] = true;

        // Reservar áreas de formato
        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                $isFunc[8][$i] = true;
                $isFunc[$i][8] = true;
            }
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $isFunc[8][$i] = true;
            $isFunc[$i][8] = true;
        }

        // Información de versión (v >= 7)
        if ($version >= 7) {
            $vBits = self::VERSION_BITS[$version];
            for ($i = 0; $i < 18; $i++) {
                $bit = (($vBits >> $i) & 1) === 1;
                $a = intdiv($i, 3);
                $b = ($size - 11) + ($i % 3);
                $matrix[$a][$b] = $bit;
                $isFunc[$a][$b] = true;
                $matrix[$b][$a] = $bit;
                $isFunc[$b][$a] = true;
            }
        }

        // 5. Colocar bits de datos en zigzag
        $dataBitIdx = 0;
        $totalBits = count($finalBytes) * 8;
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
                    $bit = false;
                    if ($dataBitIdx < $totalBits) {
                        $byte = $finalBytes[$dataBitIdx >> 3];
                        $bit = (($byte >> (7 - ($dataBitIdx & 7))) & 1) === 1;
                        $dataBitIdx++;
                    }
                    $matrix[$y][$x] = $bit;
                }
            }
            $upward = !$upward;
        }

        // 6. Elegir mejor máscara (0..7)
        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        $bestMatrix = $matrix;

        for ($mask = 0; $mask < 8; $mask++) {
            $cand = self::applyMask($matrix, $isFunc, $mask, $size);
            self::drawFormatBits($cand, self::FORMAT_BITS_L[$mask], $size);
            $penalty = self::calcPenalty($cand, $size);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestMask = $mask;
                $bestMatrix = $cand;
            }
        }

        unset($bestMask);
        return $bestMatrix;
    }

    private static function pushBits(array &$bits, int $val, int $len): void
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    private static function drawFinder(array &$matrix, array &$isFunc, int $row, int $col): void
    {
        $size = count($matrix);
        for ($dr = -1; $dr <= 7; $dr++) {
            for ($dc = -1; $dc <= 7; $dc++) {
                $r = $row + $dr;
                $c = $col + $dc;
                if ($r < 0 || $r >= $size || $c < 0 || $c >= $size) {
                    continue;
                }
                $inOuter = ($dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6) &&
                    ($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6);
                $inInner = ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4);
                $matrix[$r][$c] = ($inOuter || $inInner);
                $isFunc[$r][$c] = true;
            }
        }
    }

    private static function applyMask(array $matrix, array $isFunc, int $mask, int $size): array
    {
        $out = $matrix;
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($isFunc[$r][$c]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => (($r + $c) % 2 === 0),
                    1 => ($r % 2 === 0),
                    2 => ($c % 3 === 0),
                    3 => (($r + $c) % 3 === 0),
                    4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2 === 0),
                    5 => ((($r * $c) % 2 + ($r * $c) % 3) === 0),
                    6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2 === 0),
                    7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2 === 0),
                    default => false,
                };
                if ($invert) {
                    $out[$r][$c] = !$out[$r][$c];
                }
            }
        }
        return $out;
    }

    private static function drawFormatBits(array &$matrix, int $bits, int $size): void
    {
        // Copia 1 (alrededor de finder superior izquierdo)
        $coords1 = [
            [8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
            [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8],
        ];
        // Copia 2 (abajo izquierda y arriba derecha)
        $coords2 = [
            [$size - 1, 8], [$size - 2, 8], [$size - 3, 8], [$size - 4, 8],
            [$size - 5, 8], [$size - 6, 8], [$size - 7, 8],
            [8, $size - 8], [8, $size - 7], [8, $size - 6], [8, $size - 5],
            [8, $size - 4], [8, $size - 3], [8, $size - 2], [8, $size - 1],
        ];
        for ($i = 0; $i < 15; $i++) {
            $bit = (($bits >> (14 - $i)) & 1) === 1;
            $matrix[$coords1[$i][0]][$coords1[$i][1]] = $bit;
            $matrix[$coords2[$i][0]][$coords2[$i][1]] = $bit;
        }
    }

    private static function calcPenalty(array $m, int $size): int
    {
        $penalty = 0;
        // Regla 1: rachas horizontales y verticales
        for ($r = 0; $r < $size; $r++) {
            $run = 1;
            for ($c = 1; $c < $size; $c++) {
                if ($m[$r][$c] === $m[$r][$c - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $penalty += 3 + ($run - 5);
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $penalty += 3 + ($run - 5);
            }
        }
        for ($c = 0; $c < $size; $c++) {
            $run = 1;
            for ($r = 1; $r < $size; $r++) {
                if ($m[$r][$c] === $m[$r - 1][$c]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $penalty += 3 + ($run - 5);
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $penalty += 3 + ($run - 5);
            }
        }
        // Regla 2: bloques 2x2
        for ($r = 0; $r < $size - 1; $r++) {
            for ($c = 0; $c < $size - 1; $c++) {
                $v = $m[$r][$c];
                if ($v === $m[$r][$c + 1] && $v === $m[$r + 1][$c] && $v === $m[$r + 1][$c + 1]) {
                    $penalty += 3;
                }
            }
        }
        return $penalty;
    }

    private static function gfMul(int $a, int $b): int
    {
        $res = 0;
        for ($i = 7; $i >= 0; $i--) {
            $res = ($res << 1) ^ (($res >> 7) * 0x11D);
            if (($b >> $i) & 1) {
                $res ^= $a;
            }
        }
        return $res;
    }

    /** @return int[] */
    private static function rsGeneratorPoly(int $degree): array
    {
        $poly = array_fill(0, $degree, 0);
        $poly[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $poly[$j] = self::gfMul($poly[$j], $root);
                if ($j + 1 < $degree) {
                    $poly[$j] ^= $poly[$j + 1];
                }
            }
            $root = self::gfMul($root, 2);
        }
        return $poly;
    }

    /** @param int[] $data @param int[] $genPoly @return int[] */
    private static function rsCompute(array $data, array $genPoly): array
    {
        $deg = count($genPoly);
        $rem = array_fill(0, $deg, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($rem);
            $rem[] = 0;
            for ($i = 0; $i < $deg; $i++) {
                $rem[$i] ^= self::gfMul($genPoly[$i], $factor);
            }
        }
        return $rem;
    }
}
