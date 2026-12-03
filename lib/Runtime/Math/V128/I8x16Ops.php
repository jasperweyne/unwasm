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
 * i8x16 operations: comparisons, integer arithmetic, saturation, narrowing.
 *
 * @internal
 */
trait I8x16Ops
{
    public static function i8x16Eq(string $a, string $b): string
    {
        $r = self::ZERO;
        for ($i = 0; $i < 16; ++$i) {
            if ($a[$i] === $b[$i]) {
                $r[$i] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16Ne(string $a, string $b): string
    {
        return ~self::i8x16Eq($a, $b);
    }

    public static function i8x16LtS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v < $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16LtU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v < $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16GtS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v > $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16GtU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v > $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16LeS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v <= $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16LeU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v <= $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16GeS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v >= $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16GeU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = self::ZERO;
        foreach ($x as $i => $v) {
            if ($v >= $y[$i]) {
                $r[$i - 1] = "\xFF";
            }
        }

        return $r;
    }

    public static function i8x16Abs(string $a): string
    {
        $x = unpack('c16', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = $v < 0 ? -$v : $v;
        }

        return pack('C16', ...$x);
    }

    public static function i8x16Neg(string $a): string
    {
        $x = unpack('C16', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = -$v;
        }

        return pack('C16', ...$x);
    }

    public static function i8x16Popcnt(string $a): string
    {
        $x = unpack('C16', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $v -= ($v >> 1) & 0x55;
            $v = ($v & 0x33) + (($v >> 2) & 0x33);
            $x[$i] = ($v + ($v >> 4)) & 0x0F;
        }

        return pack('C16', ...$x);
    }

    public static function i8x16AllTrue(string $a): int
    {
        return str_contains($a, "\0") ? 0 : 1;
    }

    public static function i8x16Bitmask(string $a): int
    {
        $mask = 0;
        $lanes = unpack('C16', $a);
        assert(self::ints($lanes));
        foreach ($lanes as $i => $v) {
            $mask |= ($v >> 7) << ($i - 1);
        }

        return $mask;
    }

    public static function i8x16NarrowI16x8S(string $a, string $b): string
    {
        $r = [];
        foreach ([...self::s16($a), ...self::s16($b)] as $v) {
            $r[] = self::clamp($v, -128, 127);
        }

        return pack('C16', ...$r);
    }

    public static function i8x16NarrowI16x8U(string $a, string $b): string
    {
        $r = [];
        foreach ([...self::s16($a), ...self::s16($b)] as $v) {
            $r[] = self::clamp($v, 0, 255);
        }

        return pack('C16', ...$r);
    }

    public static function i8x16Shl(string $a, int $n): string
    {
        $n &= 7;
        $x = unpack('C16', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = $v << $n;
        }

        return pack('C16', ...$x);
    }

    public static function i8x16ShrS(string $a, int $n): string
    {
        $n &= 7;
        $x = unpack('c16', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = $v >> $n;
        }

        return pack('C16', ...$x);
    }

    public static function i8x16ShrU(string $a, int $n): string
    {
        $n &= 7;
        $x = unpack('C16', $a);
        assert(self::ints($x));
        foreach ($x as $i => $v) {
            $x[$i] = $v >> $n;
        }

        return pack('C16', ...$x);
    }

    public static function i8x16Add(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v + $y[$i];
        }

        return pack('C16', ...$x);
    }

    public static function i8x16Sub(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v - $y[$i];
        }

        return pack('C16', ...$x);
    }

    public static function i8x16AddSatS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = self::clamp($v + $y[$i], -128, 127);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16AddSatU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = min($v + $y[$i], 255);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16SubSatS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = self::clamp($v - $y[$i], -128, 127);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16SubSatU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = max($v - $y[$i], 0);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16MinS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = min($v, $y[$i]);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16MinU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = min($v, $y[$i]);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16MaxS(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = max($v, $y[$i]);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16MaxU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = max($v, $y[$i]);
        }

        return pack('C16', ...$x);
    }

    public static function i8x16AvgrU(string $a, string $b): string
    {
        $x = unpack('C16', $a);
        $y = unpack('C16', $b);
        assert(self::ints($x) && self::ints($y));
        foreach ($x as $i => $v) {
            $x[$i] = ($v + $y[$i] + 1) >> 1;
        }

        return pack('C16', ...$x);
    }
}
