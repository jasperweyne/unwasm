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

use UnWasm\Runtime\Math\Target32\F32;
use UnWasm\Runtime\Math\Target32\I32;

/**
 * Relaxed SIMD (3.0): deterministic choices among the allowed results.
 *
 * @internal
 */
trait RelaxedOps
{
    /** Unfused: the product is rounded before the addition. */
    public static function f32x4RelaxedMadd(string $a, string $b, string $c): string
    {
        return self::madd($a, $b, $c, 1.0, true);
    }

    public static function f32x4RelaxedNmadd(string $a, string $b, string $c): string
    {
        return self::madd($a, $b, $c, -1.0, true);
    }

    public static function f64x2RelaxedMadd(string $a, string $b, string $c): string
    {
        return self::madd($a, $b, $c, 1.0, false);
    }

    public static function f64x2RelaxedNmadd(string $a, string $b, string $c): string
    {
        return self::madd($a, $b, $c, -1.0, false);
    }

    /** Signed dot signed, wrapping. */
    public static function i16x8RelaxedDotI8x16I7x16S(string $a, string $b): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        $r = [];
        for ($i = 1; $i <= 16; $i += 2) {
            $r[] = ($x[$i] * $y[$i] + $x[$i + 1] * $y[$i + 1]) & 0xFFFF;
        }

        return pack('v8', ...$r);
    }

    /** Signed dot signed, wrapping. */
    public static function i32x4RelaxedDotI8x16I7x16AddS(string $a, string $b, string $c): string
    {
        $x = unpack('c16', $a);
        $y = unpack('c16', $b);
        assert(self::ints($x) && self::ints($y));
        $z = self::s32($c);
        $r = [];
        for ($i = 0; $i < 4; ++$i) {
            $sum = $z[$i + 1];
            for ($k = 4 * $i + 1; $k <= 4 * $i + 4; ++$k) {
                $sum += $x[$k] * $y[$k];
            }
            $r[] = I32::wrap($sum);
        }

        return pack('V4', ...$r);
    }

    /** Lane-wise `$sign * $a * $b + $c`, unfused. */
    private static function madd(string $a, string $b, string $c, float $sign, bool $f32): string
    {
        $x = unpack($f32 ? 'g4' : 'e2', $a);
        $y = unpack($f32 ? 'g4' : 'e2', $b);
        $z = unpack($f32 ? 'g4' : 'e2', $c);
        assert(self::floats($x) && self::floats($y) && self::floats($z));
        foreach ($x as $i => $v) {
            $p = $v * $y[$i];
            $x[$i] = $sign * ($f32 ? F32::round($p) : $p) + $z[$i];
        }

        return $f32 ? pack('g4', ...$x) : pack('e2', ...$x);
    }
}
