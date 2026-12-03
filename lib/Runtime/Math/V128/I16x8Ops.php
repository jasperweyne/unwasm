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

namespace UnWasm\Runtime\Math\V128;

/**
 * i16x8 operations: comparisons, integer arithmetic, saturation, narrowing,
 * extension.
 *
 * @internal
 */
trait I16x8Ops
{
    public static function i16x8Eq(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v === $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8Ne(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v !== $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8LtS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v < $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8LtU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v < $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8GtS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v > $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8GtU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v > $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8LeS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v <= $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8LeU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v <= $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8GeS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v >= $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8GeU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v >= $y[$i] ? 0xFFFF : 0;
        }

        return pack('v8', ...$r);
    }

    public static function i16x8ExtAddPairwiseI8x16S(string $a): string
    {
        $x = unpack('c16', $a);
        assert(self::ints($x));
        $r = [];
        for ($i = 1; $i <= 16; $i += 2) {
            $r[] = $x[$i] + $x[$i + 1];
        }

        return pack('v8', ...$r);
    }

    public static function i16x8ExtAddPairwiseI8x16U(string $a): string
    {
        $x = unpack('C16', $a);
        assert(self::ints($x));
        $r = [];
        for ($i = 1; $i <= 16; $i += 2) {
            $r[] = $x[$i] + $x[$i + 1];
        }

        return pack('v8', ...$r);
    }

    public static function i16x8Abs(string $a): string
    {
        $x = self::s16($a);
        foreach ($x as $i => $v) {
            $x[$i] = $v < 0 ? -$v : $v;
        }

        return pack('v8', ...$x);
    }

    public static function i16x8Neg(string $a): string
    {
        $x = unpack('v8', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = -$v;
        }

        return pack('v8', ...$x);
    }

    public static function i16x8Q15MulrSatS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        foreach ($x as $i => $v) {
            // only -32768 * -32768 leaves the range
            $x[$i] = min(($v * $y[$i] + 0x4000) >> 15, 0x7FFF);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8AllTrue(string $a): int
    {
        $lanes = unpack('v8', $a);
        assert(self::ints($lanes));

        return in_array(0, $lanes, true) ? 0 : 1;
    }

    public static function i16x8Bitmask(string $a): int
    {
        $mask = 0;
        $lanes = unpack('v8', $a);
        assert(self::ints($lanes));
        foreach ($lanes as $i => $v) {
            $mask |= ($v >> 15) << ($i - 1);
        }

        return $mask;
    }

    public static function i16x8NarrowI32x4S(string $a, string $b): string
    {
        $r = [];
        foreach ([...self::s32($a), ...self::s32($b)] as $v) {
            $r[] = self::clamp($v, -32768, 32767);
        }

        return pack('v8', ...$r);
    }

    public static function i16x8NarrowI32x4U(string $a, string $b): string
    {
        $r = [];
        foreach ([...self::s32($a), ...self::s32($b)] as $v) {
            $r[] = self::clamp($v, 0, 65535);
        }

        return pack('v8', ...$r);
    }

    public static function i16x8ExtendLowI8x16S(string $a): string
    {
        $lanes = unpack('c8', $a);
        assert(self::ints($lanes));

        return pack('v8', ...$lanes);
    }

    public static function i16x8ExtendHighI8x16S(string $a): string
    {
        $lanes = unpack('c8', $a, 8);
        assert(self::ints($lanes));

        return pack('v8', ...$lanes);
    }

    public static function i16x8ExtendLowI8x16U(string $a): string
    {
        $lanes = unpack('C8', $a);
        assert(self::ints($lanes));

        return pack('v8', ...$lanes);
    }

    public static function i16x8ExtendHighI8x16U(string $a): string
    {
        $lanes = unpack('C8', $a, 8);
        assert(self::ints($lanes));

        return pack('v8', ...$lanes);
    }

    public static function i16x8Shl(string $a, int $n): string
    {
        $n &= 15;
        $x = unpack('v8', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = $v << $n;
        }

        return pack('v8', ...$x);
    }

    public static function i16x8ShrS(string $a, int $n): string
    {
        $n &= 15;
        $x = self::s16($a);
        foreach ($x as $i => $v) {
            $x[$i] = $v >> $n;
        }

        return pack('v8', ...$x);
    }

    public static function i16x8ShrU(string $a, int $n): string
    {
        $n &= 15;
        $x = unpack('v8', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = $v >> $n;
        }

        return pack('v8', ...$x);
    }

    public static function i16x8Add(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v + $y[$i];
        }

        return pack('v8', ...$x);
    }

    public static function i16x8Sub(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v - $y[$i];
        }

        return pack('v8', ...$x);
    }

    public static function i16x8AddSatS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        foreach ($x as $i => $v) {
            $x[$i] = self::clamp($v + $y[$i], -32768, 32767);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8AddSatU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = min($v + $y[$i], 65535);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8SubSatS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        foreach ($x as $i => $v) {
            $x[$i] = self::clamp($v - $y[$i], -32768, 32767);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8SubSatU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = max($v - $y[$i], 0);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8Mul(string $a, string $b): string
    {
        // signed operands: the product stays within 2^30 (32-bit PHP)
        $x = self::s16($a);
        $y = self::s16($b);
        foreach ($x as $i => $v) {
            $x[$i] = $v * $y[$i];
        }

        return pack('v8', ...$x);
    }

    public static function i16x8MinS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        foreach ($x as $i => $v) {
            $x[$i] = min($v, $y[$i]);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8MinU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = min($v, $y[$i]);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8MaxS(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        foreach ($x as $i => $v) {
            $x[$i] = max($v, $y[$i]);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8MaxU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = max($v, $y[$i]);
        }

        return pack('v8', ...$x);
    }

    public static function i16x8AvgrU(string $a, string $b): string
    {
        $x = unpack('v8', $a);
        $y = unpack('v8', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = ($v + $y[$i] + 1) >> 1;
        }

        return pack('v8', ...$x);
    }

    public static function i16x8ExtMulLowI8x16S(string $a, string $b): string
    {
        return self::mul8($a, $b, true, 0);
    }

    public static function i16x8ExtMulHighI8x16S(string $a, string $b): string
    {
        return self::mul8($a, $b, true, 8);
    }

    public static function i16x8ExtMulLowI8x16U(string $a, string $b): string
    {
        return self::mul8($a, $b, false, 0);
    }

    public static function i16x8ExtMulHighI8x16U(string $a, string $b): string
    {
        return self::mul8($a, $b, false, 8);
    }

    private static function mul8(string $a, string $b, bool $signed, int $offset): string
    {
        $x = unpack($signed ? 'c8' : 'C8', $a, $offset);
        $y = unpack($signed ? 'c8' : 'C8', $b, $offset);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v * $y[$i];
        }

        return pack('v8', ...$x);
    }
}
