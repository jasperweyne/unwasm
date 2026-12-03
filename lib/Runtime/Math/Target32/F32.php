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

/**
 * f32 helpers for Int32-target code. f32 values are floats rounded to single
 * precision; bit patterns are signed 32-bit ints.
 */
final class F32
{
    /**
     * Rounds a double to the nearest f32 value.
     *
     * TODO: round with float arithmetic (Veltkamp splitting) instead of pack('g'),
     * which is cheaper but needs a tie check and range guards to stay exact.
     */
    public static function round(float $x): float
    {
        $value = unpack('g', pack('g', $x));
        assert(is_array($value) && is_float($value[1]));

        return $value[1];
    }

    /** @param int $bits f32 bit pattern (signed, or unsigned on 64-bit PHP) */
    public static function fromBits(int $bits): float
    {
        if (($bits & 0x7F800000) === 0x7F800000 && ($bits & 0x007FFFFF) !== 0) {
            // NaN: convert by hand, as the CPU would quieten a signalling NaN
            $mantissa = $bits & 0x007FFFFF;
            $sign = (($bits >> 31) & 1) !== 0 ? I32::MIN : 0;

            return F64::fromBits(I32::shl($mantissa, 29), $sign | 0x7FF00000 | ($mantissa >> 3));
        }
        $value = unpack('g', pack('V', $bits));
        assert(is_array($value) && is_float($value[1]));

        return $value[1];
    }

    /** @return int f32 bit pattern, signed */
    public static function toBits(float $x): int
    {
        if (is_nan($x)) {
            $lo = F64::toBits($x);
            $hi = I64::$regHi;

            return ($hi & I32::MIN) | 0x7F800000 | (($hi & 0xFFFFF) << 3) | (($lo >> 29) & 7);
        }
        $value = unpack('V', pack('g', $x));
        assert(is_array($value) && is_int($value[1]));

        return I32::fromU32($value[1]);
    }

    /** f32.convert_i32_u */
    public static function fromU32(int $a): float
    {
        return self::round((float) I32::toU32($a));
    }

    /**
     * f32.convert_i64_s, correctly rounded (a detour via f64 would round twice).
     */
    public static function fromI64S(int $lo, int $hi): float
    {
        if ($hi >= 0) {
            return self::fromU64($lo, $hi);
        }
        $lo = I64::sub(0, 0, $lo, $hi);

        return -self::fromU64($lo, I64::$regHi);
    }

    /** f32.convert_i64_u, correctly rounded. */
    public static function fromU64(int $lo, int $hi): float
    {
        $uhi = I32::toU32($hi);
        if ($uhi < 2097152) {
            // below 2^53: the double is exact
            return self::round($uhi * 4294967296.0 + I32::toU32($lo));
        }
        // keep 52 bits, folding the dropped 12 into a sticky bit (round to odd)
        $kept = $uhi * 1048576.0 + I32::shrU($lo, 12);
        if (($lo & 0xFFF) !== 0 && 0.0 === fmod($kept, 2.0)) {
            $kept += 1.0;
        }

        return self::round($kept * 4096.0);
    }
}
