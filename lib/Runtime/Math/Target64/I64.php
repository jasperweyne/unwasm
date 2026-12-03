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
 * i64 helpers for the Int64 target: wrapping and unsigned arithmetic that PHP's
 * native operators don't provide (PHP turns int overflow into float).
 */
final class I64
{
    private const MASK32 = 0xFFFFFFFF;

    /** 2^63 as a float. */
    private const TWO_63 = 9.223372036854775808E18;

    public static function add(int $a, int $b): int
    {
        $lo = ($a & self::MASK32) + ($b & self::MASK32);
        $hi = ($a >> 32) + ($b >> 32) + ($lo >> 32);

        return ($hi << 32) | ($lo & self::MASK32);
    }

    public static function sub(int $a, int $b): int
    {
        $lo = ($a & self::MASK32) - ($b & self::MASK32);
        $hi = ($a >> 32) - ($b >> 32) + ($lo >> 32);

        return ($hi << 32) | ($lo & self::MASK32);
    }

    public static function mul(int $a, int $b): int
    {
        $al = $a & self::MASK32;
        $ah = $a >> 32;
        $bl = $b & self::MASK32;
        $bh = $b >> 32;

        // al * bl can need 64 unsigned bits: split al into 16-bit halves (each
        // product < 2^48)
        $low = self::add(($al & 0xFFFF) * $bl, (($al >> 16) * $bl) << 16);
        // only the low 32 bits of the cross terms matter
        $cross = (($ah * $bl) & self::MASK32) + (($al * $bh) & self::MASK32);

        return self::add($low, $cross << 32);
    }

    public static function divS(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }
        if (PHP_INT_MIN === $a && -1 === $b) {
            throw Trap::integerOverflow();
        }

        return intdiv($a, $b);
    }

    public static function remS(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }

        // PHP gives 0 for PHP_INT_MIN % -1 instead of overflowing
        return $a % $b;
    }

    public static function divU(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }
        if ($b < 0) {
            return self::ltU($a, $b) ? 0 : 1;
        }
        if ($a >= 0) {
            return intdiv($a, $b);
        }
        $q = intdiv(($a >> 1) & PHP_INT_MAX, $b) << 1;
        $r = self::sub($a, self::mul($q, $b));

        return self::ltU($r, $b) ? $q : $q + 1;
    }

    public static function remU(int $a, int $b): int
    {
        return self::sub($a, self::mul(self::divU($a, $b), $b));
    }

    public static function ltU(int $a, int $b): bool
    {
        return ($a ^ PHP_INT_MIN) < ($b ^ PHP_INT_MIN);
    }

    public static function shrU(int $a, int $n): int
    {
        $n &= 63;

        return 0 === $n ? $a : ($a >> $n) & (PHP_INT_MAX >> ($n - 1));
    }

    public static function rotl(int $a, int $n): int
    {
        $n &= 63;

        return 0 === $n ? $a : ($a << $n) | self::shrU($a, 64 - $n);
    }

    public static function rotr(int $a, int $n): int
    {
        $n &= 63;

        return 0 === $n ? $a : self::shrU($a, $n) | ($a << (64 - $n));
    }

    public static function clz(int $a): int
    {
        $hi = $a >> 32;

        return 0 !== $hi ? I32::clz($hi) : 32 + I32::clz($a);
    }

    public static function ctz(int $a): int
    {
        return ($a & self::MASK32) !== 0 ? I32::ctz($a) : 32 + I32::ctz($a >> 32);
    }

    public static function popcnt(int $a): int
    {
        return I32::popcnt($a) + I32::popcnt($a >> 32);
    }

    public static function truncS(float $x): int
    {
        if (is_nan($x)) {
            throw Trap::invalidConversion();
        }
        if (!($x >= -self::TWO_63 && $x < self::TWO_63)) {
            throw Trap::integerOverflow();
        }

        return (int) $x;
    }

    public static function truncU(float $x): int
    {
        if (is_nan($x)) {
            throw Trap::invalidConversion();
        }
        if (!($x > -1.0 && $x < 2 * self::TWO_63)) {
            throw Trap::integerOverflow();
        }

        return $x < self::TWO_63 ? (int) $x : ((int) ($x - self::TWO_63)) | PHP_INT_MIN;
    }

    /** i64.trunc_sat_f*_s: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatS(float $x): int
    {
        return match (true) {
            is_nan($x) => 0,
            $x < -self::TWO_63 => PHP_INT_MIN,
            $x >= self::TWO_63 => PHP_INT_MAX,
            default => (int) $x,
        };
    }

    /** i64.trunc_sat_f*_u: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatU(float $x): int
    {
        return match (true) {
            is_nan($x) || $x <= -1.0 => 0,
            $x >= 2 * self::TWO_63 => -1,
            default => self::truncU($x),
        };
    }
}
