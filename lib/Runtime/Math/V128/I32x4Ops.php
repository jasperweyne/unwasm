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

use UnWasm\Runtime\Math\Target32\I32;

/**
 * i32x4 operations: comparisons, integer arithmetic, dot products, extension.
 *
 * @internal
 */
trait I32x4Ops
{
    public static function i32x4Eq(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v === $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4Ne(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v !== $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4LtS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v < $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4LtU(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            // flipping the sign bit orders unsigned values as signed ones
            $r[] = ($v ^ I32::MIN) < ($y[$i] ^ I32::MIN) ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4GtS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v > $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4GtU(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            // flipping the sign bit orders unsigned values as signed ones
            $r[] = ($v ^ I32::MIN) > ($y[$i] ^ I32::MIN) ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4LeS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v <= $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4LeU(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            // flipping the sign bit orders unsigned values as signed ones
            $r[] = ($v ^ I32::MIN) <= ($y[$i] ^ I32::MIN) ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4GeS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v >= $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4GeU(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        foreach ($x as $i => $v) {
            // flipping the sign bit orders unsigned values as signed ones
            $r[] = ($v ^ I32::MIN) >= ($y[$i] ^ I32::MIN) ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function i32x4ExtAddPairwiseI16x8S(string $a): string
    {
        $x = self::s16($a);
        $r = [];
        for ($i = 1; $i <= 8; $i += 2) {
            $r[] = $x[$i] + $x[$i + 1];
        }

        return pack('V4', ...$r);
    }

    public static function i32x4ExtAddPairwiseI16x8U(string $a): string
    {
        $x = unpack('v8', $a);
        assert(self::ints($x));
        $r = [];
        for ($i = 1; $i <= 8; $i += 2) {
            $r[] = $x[$i] + $x[$i + 1];
        }

        return pack('V4', ...$r);
    }

    public static function i32x4Abs(string $a): string
    {
        $x = self::s32($a);
        foreach ($x as $i => $v) {
            // the absolute value of -2^31 wraps to itself
            $x[$i] = I32::wrap(abs($v));
        }

        return pack('V4', ...$x);
    }

    public static function i32x4Neg(string $a): string
    {
        $x = self::s32($a);
        foreach ($x as $i => $v) {
            $x[$i] = I32::wrap(-$v);
        }

        return pack('V4', ...$x);
    }

    public static function i32x4AllTrue(string $a): int
    {
        return in_array(0, self::s32($a), true) ? 0 : 1;
    }

    public static function i32x4Bitmask(string $a): int
    {
        $mask = 0;
        foreach (self::s32($a) as $i => $v) {
            if ($v < 0) {
                $mask |= 1 << ($i - 1);
            }
        }

        return $mask;
    }

    public static function i32x4ExtendLowI16x8S(string $a): string
    {
        return pack('V4', ...self::s16($a, 4));
    }

    public static function i32x4ExtendHighI16x8S(string $a): string
    {
        return pack('V4', ...self::s16($a, 4, 8));
    }

    public static function i32x4ExtendLowI16x8U(string $a): string
    {
        $lanes = unpack('v4', $a);
        assert(self::ints($lanes));

        return pack('V4', ...$lanes);
    }

    public static function i32x4ExtendHighI16x8U(string $a): string
    {
        $lanes = unpack('v4', $a, 8);
        assert(self::ints($lanes));

        return pack('V4', ...$lanes);
    }

    public static function i32x4Shl(string $a, int $n): string
    {
        $n &= 31;
        $x = self::s32($a);
        foreach ($x as $i => $v) {
            // PHP's << wraps at the int width; pack keeps the low 32 bits
            $x[$i] = $v << $n;
        }

        return pack('V4', ...$x);
    }

    public static function i32x4ShrS(string $a, int $n): string
    {
        $n &= 31;
        $x = self::s32($a);
        foreach ($x as $i => $v) {
            $x[$i] = $v >> $n;
        }

        return pack('V4', ...$x);
    }

    public static function i32x4ShrU(string $a, int $n): string
    {
        $n &= 31;
        $x = self::s32($a);
        foreach ($x as $i => $v) {
            $x[$i] = I32::shrU($v, $n);
        }

        return pack('V4', ...$x);
    }

    public static function i32x4Add(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        foreach ($x as $i => $v) {
            $x[$i] = I32::wrap($v + $y[$i]);
        }

        return pack('V4', ...$x);
    }

    public static function i32x4Sub(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        foreach ($x as $i => $v) {
            $x[$i] = I32::wrap($v - $y[$i]);
        }

        return pack('V4', ...$x);
    }

    public static function i32x4Mul(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        foreach ($x as $i => $v) {
            $x[$i] = I32::mul($v, $y[$i]);
        }

        return pack('V4', ...$x);
    }

    public static function i32x4MinS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        foreach ($x as $i => $v) {
            $x[$i] = min($v, $y[$i]);
        }

        return pack('V4', ...$x);
    }

    public static function i32x4MinU(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        foreach ($x as $i => $v) {
            $x[$i] = ($v ^ I32::MIN) < ($y[$i] ^ I32::MIN) ? $v : $y[$i];
        }

        return pack('V4', ...$x);
    }

    public static function i32x4MaxS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        foreach ($x as $i => $v) {
            $x[$i] = max($v, $y[$i]);
        }

        return pack('V4', ...$x);
    }

    public static function i32x4MaxU(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        foreach ($x as $i => $v) {
            $x[$i] = ($v ^ I32::MIN) > ($y[$i] ^ I32::MIN) ? $v : $y[$i];
        }

        return pack('V4', ...$x);
    }

    public static function i32x4DotI16x8S(string $a, string $b): string
    {
        $x = self::s16($a);
        $y = self::s16($b);
        $r = [];
        for ($i = 1; $i <= 8; $i += 2) {
            // 2 * (-32768)^2 = 2^31 wraps
            $r[] = I32::wrap($x[$i] * $y[$i] + $x[$i + 1] * $y[$i + 1]);
        }

        return pack('V4', ...$r);
    }

    public static function i32x4ExtMulLowI16x8S(string $a, string $b): string
    {
        return self::mul16($a, $b, true, 0);
    }

    public static function i32x4ExtMulHighI16x8S(string $a, string $b): string
    {
        return self::mul16($a, $b, true, 8);
    }

    public static function i32x4ExtMulLowI16x8U(string $a, string $b): string
    {
        return self::mul16($a, $b, false, 0);
    }

    public static function i32x4ExtMulHighI16x8U(string $a, string $b): string
    {
        return self::mul16($a, $b, false, 8);
    }

    private static function mul16(string $a, string $b, bool $signed, int $offset): string
    {
        $x = $signed ? self::s16($a, 4, $offset) : self::u16($a, 4, $offset);
        $y = $signed ? self::s16($b, 4, $offset) : self::u16($b, 4, $offset);
        foreach ($x as $i => $v) {
            // an unsigned product may reach 2^32 (a float on 32-bit PHP)
            $x[$i] = I32::wrap($v * $y[$i]);
        }

        return pack('V4', ...$x);
    }
}
