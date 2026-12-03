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
 * Conversions between integer and float lane shapes.
 *
 * @internal
 */
trait ConversionOps
{
    public static function i32x4TruncSatF32x4S(string $a): string
    {
        $r = [];
        $lanes = unpack('g4', $a);
        assert(self::floats($lanes));
        foreach ($lanes as $v) {
            $r[] = I32::truncSatS($v);
        }

        return pack('V4', ...$r);
    }

    public static function i32x4TruncSatF32x4U(string $a): string
    {
        $r = [];
        $lanes = unpack('g4', $a);
        assert(self::floats($lanes));
        foreach ($lanes as $v) {
            $r[] = I32::truncSatU($v);
        }

        return pack('V4', ...$r);
    }

    public static function f32x4ConvertI32x4S(string $a): string
    {
        $r = [];
        foreach (self::s32($a) as $v) {
            // exact as a double, then rounded once by pack('g')
            $r[] = (float) $v;
        }

        return pack('g4', ...$r);
    }

    public static function f32x4ConvertI32x4U(string $a): string
    {
        $r = [];
        foreach (self::s32($a) as $v) {
            $r[] = (float) I32::toU32($v);
        }

        return pack('g4', ...$r);
    }

    public static function i32x4TruncSatF64x2SZero(string $a): string
    {
        $lanes = unpack('e2', $a);
        assert(self::floats($lanes));
        [, $x, $y] = $lanes;

        return pack('V4', I32::truncSatS($x), I32::truncSatS($y), 0, 0);
    }

    public static function i32x4TruncSatF64x2UZero(string $a): string
    {
        $lanes = unpack('e2', $a);
        assert(self::floats($lanes));
        [, $x, $y] = $lanes;

        return pack('V4', I32::truncSatU($x), I32::truncSatU($y), 0, 0);
    }

    public static function f64x2ConvertLowI32x4S(string $a): string
    {
        [, $x, $y] = self::s32($a, 2);

        return pack('e2', (float) $x, (float) $y);
    }

    public static function f64x2ConvertLowI32x4U(string $a): string
    {
        [, $x, $y] = self::s32($a, 2);

        return pack('e2', (float) I32::toU32($x), (float) I32::toU32($y));
    }

    public static function f32x4DemoteF64x2Zero(string $a): string
    {
        $lanes = unpack('e2', $a);
        assert(self::floats($lanes));
        [, $x, $y] = $lanes;

        return pack('g2', $x, $y)."\0\0\0\0\0\0\0\0";
    }

    public static function f64x2PromoteLowF32x4(string $a): string
    {
        $lanes = unpack('g2', $a);
        assert(self::floats($lanes));
        [, $x, $y] = $lanes;

        return pack('e2', $x, $y);
    }
}
