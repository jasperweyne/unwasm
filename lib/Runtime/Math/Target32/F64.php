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

use UnWasm\Runtime\Math\FloatOps;

/**
 * f64 helpers for Int32-target code. Bit patterns are (lo, hi) pairs of signed
 * 32-bit ints; functions returning a pattern return the low half and leave the
 * high half in I64::$regHi.
 */
final class F64
{
    use FloatOps;

    public static function fromBits(int $lo, int $hi): float
    {
        $value = unpack('e', pack('VV', $lo, $hi));
        assert(is_array($value) && is_float($value[1]));

        return $value[1];
    }

    /** @return int the low half; the high half is left in I64::$regHi */
    public static function toBits(float $x): int
    {
        $value = unpack('V2', pack('e', $x));
        assert(is_array($value) && is_int($value[1]) && is_int($value[2]));
        I64::$regHi = I32::fromU32($value[2]);

        return I32::fromU32($value[1]);
    }

    public static function neg(float $x): float
    {
        $lo = self::toBits($x);

        return self::fromBits($lo, I64::$regHi ^ I32::MIN);
    }

    public static function copysign(float $a, float $b): float
    {
        self::toBits($b);
        $sign = I64::$regHi & I32::MIN;
        $lo = self::toBits($a);

        return self::fromBits($lo, (I64::$regHi & I32::MAX) | $sign);
    }

    /** f64.promote_f32: the value is unchanged, but NaNs become quiet. */
    public static function promote(float $x): float
    {
        if (!is_nan($x)) {
            return $x;
        }
        $lo = self::toBits($x);

        return self::fromBits($lo, I64::$regHi | 0x00080000);
    }

    /** f64.convert_i32_u */
    public static function fromU32(int $a): float
    {
        return (float) I32::toU32($a);
    }

    /** f64.convert_i64_s: one rounding of the exact sum. */
    public static function fromI64S(int $lo, int $hi): float
    {
        return $hi * 4294967296.0 + I32::toU32($lo);
    }

    /** f64.convert_i64_u */
    public static function fromU64(int $lo, int $hi): float
    {
        return I32::toU32($hi) * 4294967296.0 + I32::toU32($lo);
    }
}
