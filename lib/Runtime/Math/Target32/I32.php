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

namespace UnWasm\Runtime\Math\Target32;

use UnWasm\Runtime\Exception\Trap;

/**
 * i32 helpers for Int32-target code, correct on 32-bit and 64-bit PHP. Values
 * are signed 32-bit ints; results of PHP arithmetic that leave that range (an
 * int on 64-bit PHP, a float on 32-bit PHP) are brought back with wrap().
 */
final class I32
{
    public const MIN = -2147483647 - 1;
    public const MAX = 2147483647;

    /** Reduces an integral int or float modulo 2^32 to a signed 32-bit int. */
    public static function wrap(int|float $x): int
    {
        if (is_int($x)) {
            if ($x >= self::MIN && $x <= self::MAX) {
                return $x;
            }
            if (\PHP_INT_SIZE === 8) {
                return ($x << 32) >> 32;
            }
        }
        // exact while |x| < 2^53, which holds for sums and 16-bit products
        $x = fmod((float) $x, 4294967296.0);
        if ($x >= 2147483648.0) {
            $x -= 4294967296.0;
        } elseif ($x < -2147483648.0) {
            $x += 4294967296.0;
        }

        return (int) $x;
    }

    /**
     * An unsigned 32-bit value (0 .. 2^32-1, as unpack('V') gives) as signed.
     */
    public static function fromU32(int $x): int
    {
        return $x > self::MAX ? $x | self::MIN : $x;
    }

    /** The unsigned value of an i32, as an int (64-bit PHP) or float. */
    public static function toU32(int $x): int|float
    {
        return $x < 0 ? $x + 4294967296.0 : $x;
    }

    public static function mul(int $a, int $b): int
    {
        if (\PHP_INT_SIZE === 8) {
            return ($a * $b << 32) >> 32;
        }
        // 16-bit halves: every partial product stays below 2^53
        $al = $a & 0xFFFF;
        $bl = $b & 0xFFFF;
        $mid = fmod(($a >> 16 & 0xFFFF) * $bl + $al * ($b >> 16 & 0xFFFF), 65536.0);

        return self::wrap($al * $bl + $mid * 65536.0);
    }

    public static function divS(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }
        if (self::MIN === $a && -1 === $b) {
            throw Trap::integerOverflow();
        }

        return intdiv($a, $b);
    }

    public static function divU(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }
        if ($a >= 0 && $b > 0) {
            return intdiv($a, $b);
        }

        // exact: operands below 2^32, and the quotient is never rounded up to
        // the next integer (its distance to it is at least 1/b)
        return self::wrap(floor(self::toU32($a) / self::toU32($b)));
    }

    public static function remS(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }

        // PHP gives 0 for PHP_INT_MIN % -1 instead of overflowing
        return $a % $b;
    }

    public static function remU(int $a, int $b): int
    {
        if (0 === $b) {
            throw Trap::divideByZero();
        }
        if ($a >= 0 && $b > 0) {
            return $a % $b;
        }
        $ua = self::toU32($a);
        $ub = self::toU32($b);

        return self::wrap($ua - floor($ua / $ub) * $ub);
    }

    public static function shl(int $a, int $n): int
    {
        $n &= 31;
        if (\PHP_INT_SIZE === 8) {
            return ($a << $n << 32) >> 32;
        }

        return $a << $n;
    }

    public static function shrU(int $a, int $n): int
    {
        $n &= 31;

        return 0 === $n ? $a : ($a >> $n) & (self::MAX >> ($n - 1));
    }

    public static function rotl(int $a, int $n): int
    {
        $n &= 31;

        return 0 === $n ? $a : self::shl($a, $n) | self::shrU($a, 32 - $n);
    }

    public static function rotr(int $a, int $n): int
    {
        $n &= 31;

        return 0 === $n ? $a : self::shrU($a, $n) | self::shl($a, 32 - $n);
    }

    public static function clz(int $a): int
    {
        return match (true) {
            $a < 0 => 0,
            0 === $a => 32,
            default => 32 - strlen(decbin($a)),
        };
    }

    public static function ctz(int $a): int
    {
        return match (true) {
            0 === $a => 32,
            self::MIN === $a => 31,
            default => strlen(decbin($a & -$a)) - 1,
        };
    }

    public static function popcnt(int $a): int
    {
        return substr_count(decbin($a & self::MAX), '1') + ($a < 0 ? 1 : 0);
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

        // truncate before wrapping: 4294967295.9 - 2^32 would round towards 0
        return $x >= 2147483648.0 ? (int) (floor($x) - 4294967296.0) : (int) $x;
    }

    /** i32.trunc_sat_f*_s: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatS(float $x): int
    {
        return match (true) {
            is_nan($x) => 0,
            $x <= -2147483648.0 => self::MIN,
            $x >= 2147483647.0 => self::MAX,
            default => (int) $x,
        };
    }

    /** i32.trunc_sat_f*_u: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatU(float $x): int
    {
        return match (true) {
            is_nan($x) || $x <= 0.0 => 0,
            $x >= 4294967295.0 => -1,
            default => self::truncU($x),
        };
    }
}
