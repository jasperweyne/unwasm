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

/**
 * f32 helpers. f32 values are PHP floats holding exactly representable f32
 * values; results are rounded to f32 after every operation. NaN payloads are
 * carried in the top mantissa bits of the double, so they survive bit-exact
 * operations (signalling NaNs included).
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

    /** @param int $bits f32 bit pattern (only the low 32 bits are used) */
    public static function fromBits(int $bits): float
    {
        $bits &= 0xFFFFFFFF;
        if (($bits & 0x7F800000) === 0x7F800000 && ($bits & 0x007FFFFF) !== 0) {
            // NaN: convert by hand, as the CPU would quieten a signalling NaN
            return F64::fromBits((($bits & 0x80000000) << 32) | 0x7FF0000000000000 | (($bits & 0x007FFFFF) << 29));
        }
        $value = unpack('g', pack('V', $bits));
        assert(is_array($value) && is_float($value[1]));

        return $value[1];
    }

    /** @return int f32 bit pattern, unsigned (0 .. 2^32-1) */
    public static function toBits(float $x): int
    {
        if (is_nan($x)) {
            $d = F64::toBits($x);

            return (($d >> 32) & 0x80000000) | 0x7F800000 | (($d >> 29) & 0x007FFFFF);
        }
        $value = unpack('V', pack('g', $x));
        assert(is_array($value) && is_int($value[1]));

        return $value[1];
    }

    /**
     * f32.convert_i64_s, correctly rounded (a detour via f64 would round twice).
     */
    public static function fromI64S(int $a): float
    {
        if ($a >= -9007199254740992 && $a <= 9007199254740992) {
            return self::round((float) $a);
        }
        if (PHP_INT_MIN === $a) {
            return -9.223372036854775808E18;
        }
        $m = $a < 0 ? -$a : $a;
        // keep 52 bits, folding the dropped bits into a sticky bit (round to odd)
        $f = self::round((float) (($m >> 11) | (($m & 0x7FF) !== 0 ? 1 : 0)) * 2048.0);

        return $a < 0 ? -$f : $f;
    }

    /** f32.convert_i64_u, correctly rounded. */
    public static function fromU64(int $a): float
    {
        if ($a >= 0) {
            return self::fromI64S($a);
        }

        return self::round((float) ((($a >> 12) & 0x000FFFFFFFFFFFFF) | (($a & 0xFFF) !== 0 ? 1 : 0)) * 4096.0);
    }
}
