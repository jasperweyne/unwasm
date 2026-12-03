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

use UnWasm\Runtime\Math\Target32\I64;

/**
 * i64x2 operations, on (lo, hi) pairs with the Target32 helpers.
 *
 * @internal
 */
trait I64x2Ops
{
    public static function i64x2Eq(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $m = 0 === self::cmp64($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]) ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2Ne(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $m = 0 !== self::cmp64($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]) ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2LtS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $m = self::cmp64($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]) < 0 ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2GtS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $m = self::cmp64($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]) > 0 ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2LeS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $m = self::cmp64($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]) <= 0 ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2GeS(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $m = self::cmp64($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]) >= 0 ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2Abs(string $a): string
    {
        $x = self::s32($a);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            if ($x[$i + 1] < 0) {
                $r[] = I64::sub(0, 0, $x[$i], $x[$i + 1]);
                $r[] = I64::$regHi;
            } else {
                $r[] = $x[$i];
                $r[] = $x[$i + 1];
            }
        }

        return pack('V4', ...$r);
    }

    public static function i64x2Neg(string $a): string
    {
        $x = self::s32($a);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $r[] = I64::sub(0, 0, $x[$i], $x[$i + 1]);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2AllTrue(string $a): int
    {
        return "\0\0\0\0\0\0\0\0" !== substr($a, 0, 8) && "\0\0\0\0\0\0\0\0" !== substr($a, 8) ? 1 : 0;
    }

    public static function i64x2Bitmask(string $a): int
    {
        return (ord($a[7]) >> 7) | ((ord($a[15]) >> 7) << 1);
    }

    public static function i64x2ExtendLowI32x4S(string $a): string
    {
        [, $x, $y] = self::s32($a, 2);

        return pack('V4', $x, $x >> 31, $y, $y >> 31);
    }

    public static function i64x2ExtendHighI32x4S(string $a): string
    {
        [, $x, $y] = self::s32($a, 2, 8);

        return pack('V4', $x, $x >> 31, $y, $y >> 31);
    }

    public static function i64x2ExtendLowI32x4U(string $a): string
    {
        return substr($a, 0, 4)."\0\0\0\0".substr($a, 4, 4)."\0\0\0\0";
    }

    public static function i64x2ExtendHighI32x4U(string $a): string
    {
        return substr($a, 8, 4)."\0\0\0\0".substr($a, 12, 4)."\0\0\0\0";
    }

    public static function i64x2Shl(string $a, int $n): string
    {
        $n &= 63;
        $x = self::s32($a);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $r[] = I64::shl($x[$i], $x[$i + 1], $n);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2ShrS(string $a, int $n): string
    {
        $n &= 63;
        $x = self::s32($a);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $r[] = I64::shrS($x[$i], $x[$i + 1], $n);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2ShrU(string $a, int $n): string
    {
        $n &= 63;
        $x = self::s32($a);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $r[] = I64::shrU($x[$i], $x[$i + 1], $n);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2Add(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $r[] = I64::add($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2Sub(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $r[] = I64::sub($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2Mul(string $a, string $b): string
    {
        $x = self::s32($a);
        $y = self::s32($b);
        $r = [];
        for ($i = 1; $i <= 4; $i += 2) {
            $r[] = I64::mul($x[$i], $x[$i + 1], $y[$i], $y[$i + 1]);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }

    public static function i64x2ExtMulLowI32x4S(string $a, string $b): string
    {
        return self::mul32($a, $b, true, 0);
    }

    public static function i64x2ExtMulHighI32x4S(string $a, string $b): string
    {
        return self::mul32($a, $b, true, 8);
    }

    public static function i64x2ExtMulLowI32x4U(string $a, string $b): string
    {
        return self::mul32($a, $b, false, 0);
    }

    public static function i64x2ExtMulHighI32x4U(string $a, string $b): string
    {
        return self::mul32($a, $b, false, 8);
    }

    private static function mul32(string $a, string $b, bool $signed, int $offset): string
    {
        $x = self::s32($a, 2, $offset);
        $y = self::s32($b, 2, $offset);
        $r = [];
        foreach ($x as $i => $v) {
            $w = $y[$i];
            $r[] = I64::mul($v, $signed ? $v >> 31 : 0, $w, $signed ? $w >> 31 : 0);
            $r[] = I64::$regHi;
        }

        return pack('V4', ...$r);
    }
}
