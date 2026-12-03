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

use UnWasm\Runtime\Math\Target32\F64;

/**
 * f32x4 and f64x2 operations: comparisons, rounding, arithmetic, min/max.
 *
 * @internal
 */
trait FloatLaneOps
{
    public static function f32x4Eq(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v === $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function f32x4Ne(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v !== $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function f32x4Lt(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v < $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function f32x4Gt(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v > $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function f32x4Le(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v <= $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    public static function f32x4Ge(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $r[] = $v >= $y[$i] ? -1 : 0;
        }

        return pack('V4', ...$r);
    }

    /** pmin/pmax: one of the operands' lanes, bit for bit. */
    private static function pminmax(string $a, string $b, bool $max, bool $f32): string
    {
        $x = unpack($f32 ? 'g4' : 'e2', $a);
        $y = unpack($f32 ? 'g4' : 'e2', $b);
        assert(self::floats($x) && self::floats($y));
        $size = $f32 ? 4 : 8;
        $r = '';
        foreach ($x as $i => $v) {
            $pickB = $max ? $v < $y[$i] : $y[$i] < $v;
            $r .= substr($pickB ? $b : $a, ($i - 1) * $size, $size);
        }

        return $r;
    }

    public static function f32x4Ceil(string $a): string
    {
        $x = unpack('g4', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::ceil($v);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Floor(string $a): string
    {
        $x = unpack('g4', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::floor($v);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Trunc(string $a): string
    {
        $x = unpack('g4', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::trunc($v);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Nearest(string $a): string
    {
        $x = unpack('g4', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::nearest($v);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Abs(string $a): string
    {
        return $a & self::F32_ABS;
    }

    public static function f32x4Neg(string $a): string
    {
        return $a ^ self::F32_SIGN;
    }

    public static function f32x4Sqrt(string $a): string
    {
        $x = unpack('g4', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = sqrt($v);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Add(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v + $y[$i];
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Sub(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v - $y[$i];
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Mul(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v * $y[$i];
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Div(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = fdiv($v, $y[$i]);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Min(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = F64::min($v, $y[$i]);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4Max(string $a, string $b): string
    {
        $x = unpack('g4', $a);
        $y = unpack('g4', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = F64::max($v, $y[$i]);
        }

        return pack('g4', ...$x);
    }

    public static function f32x4PMin(string $a, string $b): string
    {
        return self::pminmax($a, $b, false, true);
    }

    public static function f32x4PMax(string $a, string $b): string
    {
        return self::pminmax($a, $b, true, true);
    }

    public static function f64x2Eq(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $m = $v === $y[$i] ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function f64x2Ne(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $m = $v !== $y[$i] ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function f64x2Lt(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $m = $v < $y[$i] ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function f64x2Gt(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $m = $v > $y[$i] ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function f64x2Le(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $m = $v <= $y[$i] ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function f64x2Ge(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        $r = [];
        foreach ($x as $i => $v) {
            $m = $v >= $y[$i] ? -1 : 0;
            $r[] = $m;
            $r[] = $m;
        }

        return pack('V4', ...$r);
    }

    public static function f64x2Ceil(string $a): string
    {
        $x = unpack('e2', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::ceil($v);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Floor(string $a): string
    {
        $x = unpack('e2', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::floor($v);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Trunc(string $a): string
    {
        $x = unpack('e2', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::trunc($v);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Nearest(string $a): string
    {
        $x = unpack('e2', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = F64::nearest($v);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Abs(string $a): string
    {
        return $a & self::F64_ABS;
    }

    public static function f64x2Neg(string $a): string
    {
        return $a ^ self::F64_SIGN;
    }

    public static function f64x2Sqrt(string $a): string
    {
        $x = unpack('e2', $a);
        assert(self::floats($x));
        foreach ($x as $i => $v) {
            $x[$i] = sqrt($v);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Add(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v + $y[$i];
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Sub(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v - $y[$i];
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Mul(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = $v * $y[$i];
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Div(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = fdiv($v, $y[$i]);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Min(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = F64::min($v, $y[$i]);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2Max(string $a, string $b): string
    {
        $x = unpack('e2', $a);
        $y = unpack('e2', $b);
        assert(self::floats($x) && self::floats($y));
        foreach ($x as $i => $v) {
            $x[$i] = F64::max($v, $y[$i]);
        }

        return pack('e2', ...$x);
    }

    public static function f64x2PMin(string $a, string $b): string
    {
        return self::pminmax($a, $b, false, false);
    }

    public static function f64x2PMax(string $a, string $b): string
    {
        return self::pminmax($a, $b, true, false);
    }
}
