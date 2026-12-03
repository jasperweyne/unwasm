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

namespace UnWasm\Runtime\Math\Target64;

use UnWasm\Runtime\Exception\Trap;

/**
 * i32 helpers for the Int64 target. i32 values are sign-canonical PHP ints.
 */
final class I32
{
    private const MASK = 0xFFFFFFFF;

    public static function divS(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }
        if (-2147483648 === $a && -1 === $b) {
            throw Trap::integerOverflow();
        }

        return intdiv($a, $b);
    }

    public static function divU(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }

        return intdiv($a & self::MASK, $b & self::MASK) << 32 >> 32;
    }

    public static function remS(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }

        return $a % $b;
    }

    public static function remU(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }

        return (($a & self::MASK) % ($b & self::MASK)) << 32 >> 32;
    }

    public static function rotl(int $a, int $n): int
    {
        $n &= 31;
        $u = $a & self::MASK;

        return (($u << $n) | ($u >> (32 - $n))) << 32 >> 32;
    }

    public static function rotr(int $a, int $n): int
    {
        $n &= 31;
        $u = $a & self::MASK;

        return (($u >> $n) | ($u << (32 - $n))) << 32 >> 32;
    }

    public static function clz(int $a): int
    {
        $u = $a & self::MASK;
        if (0 === $u) {
            return 32;
        }
        $n = 0;
        if (($u & 0xFFFF0000) === 0) {
            $n += 16;
            $u <<= 16;
        }
        if (($u & 0xFF000000) === 0) {
            $n += 8;
            $u <<= 8;
        }
        if (($u & 0xF0000000) === 0) {
            $n += 4;
            $u <<= 4;
        }
        if (($u & 0xC0000000) === 0) {
            $n += 2;
            $u <<= 2;
        }
        if (($u & 0x80000000) === 0) {
            ++$n;
        }

        return $n;
    }

    public static function ctz(int $a): int
    {
        $u = $a & self::MASK;
        if (0 === $u) {
            return 32;
        }
        $n = 0;
        if (($u & 0xFFFF) === 0) {
            $n += 16;
            $u >>= 16;
        }
        if (($u & 0xFF) === 0) {
            $n += 8;
            $u >>= 8;
        }
        if (($u & 0xF) === 0) {
            $n += 4;
            $u >>= 4;
        }
        if (($u & 0x3) === 0) {
            $n += 2;
            $u >>= 2;
        }
        if (($u & 0x1) === 0) {
            ++$n;
        }

        return $n;
    }

    public static function popcnt(int $a): int
    {
        $u = $a & self::MASK;
        $u -= ($u >> 1) & 0x55555555;
        $u = ($u & 0x33333333) + (($u >> 2) & 0x33333333);
        $u = ($u + ($u >> 4)) & 0x0F0F0F0F;

        return (($u * 0x01010101) & self::MASK) >> 24;
    }

    public static function truncS(float $x): int
    {
        if (is_nan($x)) {
            throw Trap::invalidConversion();
        }
        if (!($x > -2147483649.0 && $x < 2147483648.0)) {
            throw Trap::integerOverflow();
        }

        return (int) $x;
    }

    public static function truncU(float $x): int
    {
        if (is_nan($x)) {
            throw Trap::invalidConversion();
        }
        if (!($x > -1.0 && $x < 4294967296.0)) {
            throw Trap::integerOverflow();
        }

        return ((int) $x) << 32 >> 32;
    }

    /** i32.trunc_sat_f*_s: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatS(float $x): int
    {
        return match (true) {
            is_nan($x) => 0,
            $x <= -2147483648.0 => -2147483648,
            $x >= 2147483647.0 => 2147483647,
            default => (int) $x,
        };
    }

    /** i32.trunc_sat_f*_u: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatU(float $x): int
    {
        return match (true) {
            is_nan($x) || $x <= 0.0 => 0,
            $x >= 4294967295.0 => -1,
            default => ((int) $x) << 32 >> 32,
        };
    }
}
