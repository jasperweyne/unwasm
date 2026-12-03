<?php

/*
 * Copyright 2026 Jasper Weyne
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

declare(strict_types=1);

namespace UnWasm\Runtime\Math;

use UnWasm\Runtime\Math\Target32\F32;
use UnWasm\Runtime\Math\Target32\I32;

/**
 * v128 operations (WebAssembly 2.0 SIMD). A v128 is a 16-byte binary string,
 * the same little-endian layout as in linear memory, so loads and stores are
 * plain byte copies and the bitwise operations are PHP's string operators. An
 * array of lanes would make lane arithmetic faster, but memory access,
 * constants and bitwise operations slower; a string also needs no conversion at
 * the memory boundary, is the same on every target, and has value semantics, as
 * a v128 does.
 *
 * The code runs on 32-bit and 64-bit PHP and serves both targets: lanes are
 * unpacked with explicit little-endian formats, i32 lanes are handled as signed
 * 32-bit ints (sums and products are wrapped before packing) and i64 lanes as
 * (lo, hi) pairs with the Target32 helpers. Only the i64 scalar interface
 * differs per target: i64x2Splat/ExtractLane/ReplaceLane take or return an int
 * (Int64 target), the *Pair variants two halves (Int32 target, which extracts
 * the halves as i32 lanes). f32 scalars keep NaN payloads (F32::fromBits/toBits);
 * f32 lane arithmetic is done in double precision and rounded once by pack('g'),
 * which is exact for these operations.
 *
 * Methods are named after the instructions (i32x4.add is i32x4Add). The
 * extend-low operations read only the first 8 bytes, so the extending loads
 * pass the 8 loaded bytes directly.
 *
 * This class has the lane helpers, splat/extract/replace and the shuffles; the
 * other operations are in traits per lane shape (V128\*), composed here, so
 * generated code calls them all on V128.
 *
 * On purpose, each lane operation has its own loop and calls unpack() directly
 * where the format is portable: a shared helper that picks the operation per
 * lane measured up to 32% slower, and a helper per unpack up to 37%. Each
 * unpack() result is checked by an assert(), which production settings
 * (zend.assertions=-1) compile out.
 *
 * TODO: lane operations unpack, loop and repack; SWAR on unpack('V4') words, or
 * lane access inlined by the compiler, if SIMD-heavy modules turn up.
 */
final class V128
{
    use V128\I8x16Ops;
    use V128\I16x8Ops;
    use V128\I32x4Ops;
    use V128\I64x2Ops;
    use V128\FloatLaneOps;
    use V128\ConversionOps;
    use V128\RelaxedOps;

    public const ZERO = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    private const F32_ABS = "\xFF\xFF\xFF\x7F\xFF\xFF\xFF\x7F\xFF\xFF\xFF\x7F\xFF\xFF\xFF\x7F";
    private const F32_SIGN = "\0\0\0\x80\0\0\0\x80\0\0\0\x80\0\0\0\x80";
    private const F64_ABS = "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xFF\x7F";
    private const F64_SIGN = "\0\0\0\0\0\0\0\x80\0\0\0\0\0\0\0\x80";

    /** @phpstan-assert-if-true array<int, int> $lanes */
    private static function ints(mixed $lanes): bool
    {
        if (!is_array($lanes)) {
            return false;
        }
        foreach ($lanes as $k => $x) {
            if (!is_int($k) || !is_int($x)) {
                return false;
            }
        }

        return true;
    }

    /** @phpstan-assert-if-true array<int, float> $lanes */
    private static function floats(mixed $lanes): bool
    {
        if (!is_array($lanes)) {
            return false;
        }
        foreach ($lanes as $k => $x) {
            if (!is_int($k) || !is_float($x)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Unsigned 16-bit lanes, keyed from 1.
     *
     * @return array<int, int>
     */
    private static function u16(string $v, int $n = 8, int $offset = 0): array
    {
        $lanes = unpack("v$n", $v, $offset);
        assert(self::ints($lanes));

        return $lanes;
    }

    /**
     * Signed 16-bit lanes, keyed from 1.
     *
     * @return array<int, int>
     */
    private static function s16(string $v, int $n = 8, int $offset = 0): array
    {
        $lanes = self::u16($v, $n, $offset);
        foreach ($lanes as $i => $x) {
            $lanes[$i] = ($x ^ 0x8000) - 0x8000;
        }

        return $lanes;
    }

    /**
     * Signed 32-bit lanes, keyed from 1 (unpack('V') is unsigned on 64-bit PHP
     * and signed on 32-bit PHP).
     *
     * @return array<int, int>
     */
    private static function s32(string $v, int $n = 4, int $offset = 0): array
    {
        $lanes = unpack("V$n", $v, $offset);
        assert(self::ints($lanes));
        foreach ($lanes as $i => $x) {
            if ($x > I32::MAX) {
                $lanes[$i] = $x | I32::MIN;
            }
        }

        return $lanes;
    }

    /** The i64 lanes' halves compared: -1, 0 or 1 (signed). */
    private static function cmp64(int $al, int $ah, int $bl, int $bh): int
    {
        return $ah !== $bh ? $ah <=> $bh : ($al ^ I32::MIN) <=> ($bl ^ I32::MIN);
    }

    private static function clamp(int $x, int $min, int $max): int
    {
        return $x < $min ? $min : ($x > $max ? $max : $x);
    }

    public static function i8x16Splat(int $x): string
    {
        return str_repeat(chr($x & 255), 16);
    }

    public static function i16x8Splat(int $x): string
    {
        return str_repeat(pack('v', $x), 8);
    }

    public static function i32x4Splat(int $x): string
    {
        return str_repeat(pack('V', $x), 4);
    }

    /** Int64 target (64-bit PHP). */
    public static function i64x2Splat(int $x): string
    {
        return str_repeat(pack('P', $x), 2);
    }

    /** Int32 target: the i64 as halves. */
    public static function i64x2SplatPair(int $lo, int $hi): string
    {
        return str_repeat(pack('VV', $lo, $hi), 2);
    }

    public static function f32x4Splat(float $x): string
    {
        return str_repeat(pack('V', F32::toBits($x)), 4);
    }

    public static function f64x2Splat(float $x): string
    {
        return str_repeat(pack('e', $x), 2);
    }

    public static function i8x16ExtractLaneS(string $v, int $lane): int
    {
        return (ord($v[$lane]) ^ 128) - 128;
    }

    public static function i8x16ExtractLaneU(string $v, int $lane): int
    {
        return ord($v[$lane]);
    }

    public static function i16x8ExtractLaneS(string $v, int $lane): int
    {
        $lanes = unpack('v', $v, 2 * $lane);
        assert(self::ints($lanes));

        return ($lanes[1] ^ 0x8000) - 0x8000;
    }

    public static function i16x8ExtractLaneU(string $v, int $lane): int
    {
        $lanes = unpack('v', $v, 2 * $lane);
        assert(self::ints($lanes));

        return $lanes[1];
    }

    /**
     * Also the halves of an i64 lane on the Int32 target (lanes 2k, 2k + 1).
     */
    public static function i32x4ExtractLane(string $v, int $lane): int
    {
        return self::s32($v, 1, 4 * $lane)[1];
    }

    /** Int64 target (64-bit PHP). */
    public static function i64x2ExtractLane(string $v, int $lane): int
    {
        $value = unpack('P', $v, 8 * $lane);
        assert(self::ints($value));

        return $value[1];
    }

    public static function f32x4ExtractLane(string $v, int $lane): float
    {
        return F32::fromBits(self::s32($v, 1, 4 * $lane)[1]);
    }

    public static function f64x2ExtractLane(string $v, int $lane): float
    {
        $lanes = unpack('e', $v, 8 * $lane);
        assert(self::floats($lanes));

        return $lanes[1];
    }

    public static function i8x16ReplaceLane(string $v, int $lane, int $x): string
    {
        $v[$lane] = chr($x & 255);

        return $v;
    }

    public static function i16x8ReplaceLane(string $v, int $lane, int $x): string
    {
        return substr_replace($v, pack('v', $x), 2 * $lane, 2);
    }

    public static function i32x4ReplaceLane(string $v, int $lane, int $x): string
    {
        return substr_replace($v, pack('V', $x), 4 * $lane, 4);
    }

    /** Int64 target (64-bit PHP). */
    public static function i64x2ReplaceLane(string $v, int $lane, int $x): string
    {
        return substr_replace($v, pack('P', $x), 8 * $lane, 8);
    }

    /** Int32 target: the i64 as halves. */
    public static function i64x2ReplaceLanePair(string $v, int $lane, int $lo, int $hi): string
    {
        return substr_replace($v, pack('VV', $lo, $hi), 8 * $lane, 8);
    }

    public static function f32x4ReplaceLane(string $v, int $lane, float $x): string
    {
        return substr_replace($v, pack('V', F32::toBits($x)), 4 * $lane, 4);
    }

    public static function f64x2ReplaceLane(string $v, int $lane, float $x): string
    {
        return substr_replace($v, pack('e', $x), 8 * $lane, 8);
    }

    public static function i8x16Swizzle(string $a, string $s): string
    {
        $r = self::ZERO;
        for ($i = 0; $i < 16; ++$i) {
            $k = ord($s[$i]);
            if ($k < 16) {
                $r[$i] = $a[$k];
            }
        }

        return $r;
    }

    /** @param string $lanes the 16 lane indices (0..31), one per byte */
    public static function i8x16Shuffle(string $a, string $b, string $lanes): string
    {
        $ab = $a.$b;
        $r = self::ZERO;
        for ($i = 0; $i < 16; ++$i) {
            $r[$i] = $ab[ord($lanes[$i])];
        }

        return $r;
    }
}
