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

use UnWasm\Runtime\Math\FloatOps;

/**
 * f64 helpers. Floats are PHP floats; operations that must be bit-exact
 * (negation, copysign, reinterpretation) work on the bit pattern, because PHP
 * arithmetic can change NaN payloads.
 */
final class F64
{
    use FloatOps;

    public static function fromBits(int $bits): float
    {
        $value = unpack('e', pack('P', $bits));
        assert(is_array($value) && is_float($value[1]));

        return $value[1];
    }

    public static function toBits(float $x): int
    {
        $value = unpack('P', pack('e', $x));
        assert(is_array($value) && is_int($value[1]));

        return $value[1];
    }

    public static function neg(float $x): float
    {
        return self::fromBits(self::toBits($x) ^ PHP_INT_MIN);
    }

    public static function copysign(float $a, float $b): float
    {
        return self::fromBits((self::toBits($a) & PHP_INT_MAX) | (self::toBits($b) & PHP_INT_MIN));
    }

    /** f64.promote_f32: the value is unchanged, but NaNs become quiet. */
    public static function promote(float $x): float
    {
        return is_nan($x) ? self::fromBits(self::toBits($x) | 0x0008000000000000) : $x;
    }

    /** f64.convert_i64_u */
    public static function fromU64(int $a): float
    {
        if ($a >= 0) {
            return (float) $a;
        }

        // halve with round-to-odd, convert, double: correctly rounded
        return ((float) ((($a >> 1) & PHP_INT_MAX) | ($a & 1))) * 2.0;
    }
}
