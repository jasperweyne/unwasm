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
use UnWasm\Runtime\Math\Target64\I64 as Native;

/**
 * The i64 of Int32-target code. Generated code keeps an i64 as a (lo, hi) pair
 * of signed 32-bit ints and calls the static helpers: those producing an i64
 * return the low half and leave the high half in $regHi, which the caller reads
 * right away (the same register carries the high half of i64 function results).
 * On 64-bit PHP the halves are joined and the native helpers do the work; the
 * portable code paths run on 32-bit PHP.
 *
 * Where an i64 is one value (globals, GC fields, constant expressions and the
 * PHP boundary when it does not fit a PHP int), it is an instance: the two
 * halves, immutable.
 */
final class I64
{
    private const TWO_32 = 4294967296.0;

    /** High half of the last i64 result. */
    public static int $regHi = 0;

    public function __construct(
        /** Low 32 bits, as a signed 32-bit int. */
        public readonly int $lo,
        /** High 32 bits, as a signed 32-bit int. */
        public readonly int $hi,
    ) {
    }

    private static function join(int $lo, int $hi): int
    {
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }

    private static function split(int $x): int
    {
        self::$regHi = $x >> 32;

        return ($x << 32) >> 32;
    }

    /** Sets the result $hi:$lo and returns $lo. */
    private static function result(int $lo, int $hi): int
    {
        self::$regHi = $hi;

        return $lo;
    }

    public static function add(int $al, int $ah, int $bl, int $bh): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::split(Native::add(self::join($al, $ah), self::join($bl, $bh)));
        }
        $lo = I32::toU32($al) + I32::toU32($bl);
        $carry = $lo >= self::TWO_32 ? 1 : 0;

        return self::result(I32::wrap($lo), I32::wrap($ah + $bh + $carry));
    }

    public static function sub(int $al, int $ah, int $bl, int $bh): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::split(Native::sub(self::join($al, $ah), self::join($bl, $bh)));
        }
        $lo = I32::toU32($al) - I32::toU32($bl);
        $borrow = $lo < 0 ? 1 : 0;

        return self::result(I32::wrap($lo), I32::wrap($ah - $bh - $borrow));
    }

    public static function mul(int $al, int $ah, int $bl, int $bh): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::split(Native::mul(self::join($al, $ah), self::join($bl, $bh)));
        }
        // 16-bit limbs; column sums stay far below 2^53
        $a = [$al & 0xFFFF, $al >> 16 & 0xFFFF, $ah & 0xFFFF, $ah >> 16 & 0xFFFF];
        $b = [$bl & 0xFFFF, $bl >> 16 & 0xFFFF, $bh & 0xFFFF, $bh >> 16 & 0xFFFF];
        $r = [];
        $carry = 0.0;
        for ($col = 0; $col < 4; ++$col) {
            $sum = $carry;
            for ($i = 0; $i <= $col; ++$i) {
                $sum += (float) ($a[$i] * $b[$col - $i]);
            }
            $r[$col] = fmod($sum, 65536.0);
            $carry = floor($sum / 65536.0);
        }

        return self::result(I32::wrap($r[0] + $r[1] * 65536.0), I32::wrap($r[2] + $r[3] * 65536.0));
    }

    public static function divS(int $al, int $ah, int $bl, int $bh): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::split(Native::divS(self::join($al, $ah), self::join($bl, $bh)));
        }
        if (($bl | $bh) === 0) {
            throw Trap::divideByZero();
        }
        if (0 === $al && I32::MIN === $ah && -1 === $bl && -1 === $bh) {
            throw Trap::integerOverflow();
        }
        [$ql, $qh] = self::udivmod(...self::abs($al, $ah), ...self::abs($bl, $bh));

        return ($ah < 0) !== ($bh < 0) ? self::sub(0, 0, $ql, $qh) : self::result($ql, $qh);
    }

    public static function divU(int $al, int $ah, int $bl, int $bh): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::split(Native::divU(self::join($al, $ah), self::join($bl, $bh)));
        }
        if (($bl | $bh) === 0) {
            throw Trap::divideByZero();
        }
        [$ql, $qh] = self::udivmod($al, $ah, $bl, $bh);

        return self::result($ql, $qh);
    }

    public static function remS(int $al, int $ah, int $bl, int $bh): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::split(Native::remS(self::join($al, $ah), self::join($bl, $bh)));
        }
        if (($bl | $bh) === 0) {
            throw Trap::divideByZero();
        }
        [, , $rl, $rh] = self::udivmod(...self::abs($al, $ah), ...self::abs($bl, $bh));

        return $ah < 0 ? self::sub(0, 0, $rl, $rh) : self::result($rl, $rh);
    }

    public static function remU(int $al, int $ah, int $bl, int $bh): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::split(Native::remU(self::join($al, $ah), self::join($bl, $bh)));
        }
        if (($bl | $bh) === 0) {
            throw Trap::divideByZero();
        }
        [, , $rl, $rh] = self::udivmod($al, $ah, $bl, $bh);

        return self::result($rl, $rh);
    }

    /**
     * @return array{int, int} the absolute value (2^63 stays 2^63, unsigned)
     */
    private static function abs(int $lo, int $hi): array
    {
        if ($hi >= 0) {
            return [$lo, $hi];
        }
        $lo = self::sub(0, 0, $lo, $hi);

        return [$lo, self::$regHi];
    }

    /**
     * Unsigned 64-bit division by shifting and subtracting (32-bit PHP).
     *
     * @return array{int, int, int, int} quotient lo, hi, remainder lo, hi
     */
    private static function udivmod(int $nl, int $nh, int $dl, int $dh): array
    {
        if (0 === $nh && 0 === $dh && $nl >= 0 && $dl > 0) {
            return [intdiv($nl, $dl), 0, $nl % $dl, 0];
        }
        [$ql, $qh, $rl, $rh] = [0, 0, 0, 0];
        for ($i = 63; $i >= 0; --$i) {
            // remainder = remainder << 1 | bit i of the dividend
            $rh = I32::shl($rh, 1) | ($rl >> 31 & 1);
            $bit = $i >= 32 ? $nh >> ($i - 32) & 1 : $nl >> $i & 1;
            $rl = I32::shl($rl, 1) | $bit;
            if (!self::ltU($rl, $rh, $dl, $dh)) {
                $rl = self::sub($rl, $rh, $dl, $dh);
                $rh = self::$regHi;
                if ($i >= 32) {
                    $qh |= I32::shl(1, $i - 32);
                } else {
                    $ql |= I32::shl(1, $i);
                }
            }
        }

        return [$ql, $qh, $rl, $rh];
    }

    /** Unsigned a < b. */
    public static function ltU(int $al, int $ah, int $bl, int $bh): bool
    {
        return $ah !== $bh ? ($ah ^ I32::MIN) < ($bh ^ I32::MIN) : ($al ^ I32::MIN) < ($bl ^ I32::MIN);
    }

    public static function shl(int $lo, int $hi, int $n): int
    {
        $n &= 63;

        return match (true) {
            0 === $n => self::result($lo, $hi),
            $n < 32 => self::result(I32::shl($lo, $n), I32::shl($hi, $n) | I32::shrU($lo, 32 - $n)),
            default => self::result(0, I32::shl($lo, $n - 32)),
        };
    }

    public static function shrS(int $lo, int $hi, int $n): int
    {
        $n &= 63;

        return match (true) {
            0 === $n => self::result($lo, $hi),
            $n < 32 => self::result(I32::shrU($lo, $n) | I32::shl($hi, 32 - $n), $hi >> $n),
            default => self::result($hi >> ($n - 32), $hi >> 31),
        };
    }

    public static function shrU(int $lo, int $hi, int $n): int
    {
        $n &= 63;

        return match (true) {
            0 === $n => self::result($lo, $hi),
            $n < 32 => self::result(I32::shrU($lo, $n) | I32::shl($hi, 32 - $n), I32::shrU($hi, $n)),
            default => self::result(I32::shrU($hi, $n - 32), 0),
        };
    }

    public static function rotl(int $lo, int $hi, int $n): int
    {
        $n &= 63;
        $ll = self::shl($lo, $hi, $n);
        $lh = self::$regHi;
        $rl = self::shrU($lo, $hi, 64 - $n);

        return 0 === $n ? self::result($lo, $hi) : self::result($ll | $rl, $lh | self::$regHi);
    }

    public static function rotr(int $lo, int $hi, int $n): int
    {
        return self::rotl($lo, $hi, 64 - ($n & 63));
    }

    public static function clz(int $lo, int $hi): int
    {
        return self::result(0 !== $hi ? I32::clz($hi) : 32 + I32::clz($lo), 0);
    }

    public static function ctz(int $lo, int $hi): int
    {
        return self::result(0 !== $lo ? I32::ctz($lo) : 32 + I32::ctz($hi), 0);
    }

    public static function popcnt(int $lo, int $hi): int
    {
        return self::result(I32::popcnt($lo) + I32::popcnt($hi), 0);
    }

    /** Splits an integral float in [-2^63, 2^64) into halves (wrapping). */
    private static function fromFloat(float $x): int
    {
        $hi = floor($x / self::TWO_32);

        return self::result(I32::wrap($x - $hi * self::TWO_32), I32::wrap($hi));
    }

    public static function truncS(float $x): int
    {
        if (is_nan($x)) {
            throw Trap::invalidConversion();
        }
        if (!($x >= -9.223372036854775808E18 && $x < 9.223372036854775808E18)) {
            throw Trap::integerOverflow();
        }

        return self::fromFloat($x < 0 ? ceil($x) : floor($x));
    }

    public static function truncU(float $x): int
    {
        if (is_nan($x)) {
            throw Trap::invalidConversion();
        }
        if (!($x > -1.0 && $x < 1.8446744073709551616E19)) {
            throw Trap::integerOverflow();
        }

        return self::fromFloat($x < 0 ? 0.0 : floor($x));
    }

    /** i64.trunc_sat_f*_s: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatS(float $x): int
    {
        return match (true) {
            is_nan($x) => self::result(0, 0),
            $x < -9.223372036854775808E18 => self::result(0, I32::MIN),
            $x >= 9.223372036854775808E18 => self::result(-1, I32::MAX),
            default => self::truncS($x),
        };
    }

    /** i64.trunc_sat_f*_u: NaN becomes 0, out-of-range values saturate. */
    public static function truncSatU(float $x): int
    {
        return match (true) {
            is_nan($x) || $x <= -1.0 => self::result(0, 0),
            $x >= 1.8446744073709551616E19 => self::result(-1, -1),
            default => self::truncU($x),
        };
    }

    /** i64.load: 8 bytes little-endian at $offset (bounds already checked). */
    public static function load(string $memory, int $offset): int
    {
        $value = unpack('V2', $memory, $offset);
        assert(is_array($value) && is_int($value[1]) && is_int($value[2]));

        return self::result(I32::fromU32($value[1]), I32::fromU32($value[2]));
    }

    /** From a PHP int (any int on 32-bit PHP; the full range on 64-bit). */
    public static function fromInt(int $value): self
    {
        if (\PHP_INT_SIZE === 4) {
            return new self($value, $value >> 31);
        }

        return new self(($value << 32) >> 32, $value >> 32);
    }

    /** From a signed decimal string (wrapping modulo 2^64). */
    public static function fromString(string $decimal): self
    {
        if (1 !== preg_match('/^([+-]?)(\d+)$/', $decimal, $m)) {
            throw new \InvalidArgumentException("Not a decimal integer: '$decimal'");
        }
        [$lo, $hi] = [0, 0];
        foreach (str_split($m[2]) as $digit) {
            $lo = self::mul($lo, $hi, 10, 0);
            $hi = self::$regHi;
            $lo = self::add($lo, $hi, (int) $digit, 0);
            $hi = self::$regHi;
        }
        if ('-' === $m[1]) {
            $lo = self::sub(0, 0, $lo, $hi);
            $hi = self::$regHi;
        }

        return new self($lo, $hi);
    }

    /**
     * The value in host form: an int when it fits PHP's ints on this host
     * (always on 64-bit PHP), else the I64 itself.
     */
    public static function host(self $value): int|self
    {
        return $value->fitsInt() ? $value->toInt() : $value;
    }

    /** Whether the value fits a PHP int on this host. */
    public function fitsInt(): bool
    {
        return \PHP_INT_SIZE === 8 || $this->hi === ($this->lo >> 31);
    }

    /**
     * As a PHP int; throws when it does not fit (only possible on 32-bit PHP).
     */
    public function toInt(): int
    {
        if (\PHP_INT_SIZE === 8) {
            return self::join($this->lo, $this->hi);
        }
        if (!$this->fitsInt()) {
            throw new \OverflowException($this->toString().' does not fit a 32-bit PHP int');
        }

        return $this->lo;
    }

    /** Signed decimal representation. */
    public function toString(): string
    {
        if (\PHP_INT_SIZE === 8) {
            return (string) $this->toInt();
        }
        [$lo, $hi, $sign] = [$this->lo, $this->hi, ''];
        if ($hi < 0) {
            $sign = '-';
            $lo = self::sub(0, 0, $lo, $hi);
            $hi = self::$regHi;
        }
        $digits = '';
        do {
            $q = self::divU($lo, $hi, 10, 0);
            $qh = self::$regHi;
            $digits = (string) I32::wrap($lo - self::mul($q, $qh, 10, 0)).$digits;
            [$lo, $hi] = [$q, $qh];
        } while (0 !== $lo || 0 !== $hi);

        return $sign.$digits;
    }

    /** Wrapping addition (for constant expressions). */
    public static function addBoxed(self $a, self $b): self
    {
        return new self(self::add($a->lo, $a->hi, $b->lo, $b->hi), self::$regHi);
    }

    /** Wrapping subtraction (for constant expressions). */
    public static function subBoxed(self $a, self $b): self
    {
        return new self(self::sub($a->lo, $a->hi, $b->lo, $b->hi), self::$regHi);
    }

    /** Wrapping multiplication (for constant expressions). */
    public static function mulBoxed(self $a, self $b): self
    {
        return new self(self::mul($a->lo, $a->hi, $b->lo, $b->hi), self::$regHi);
    }
}
