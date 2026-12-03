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

namespace UnWasm\Runtime\Math;

/**
 * Float operations that do not depend on the integer width, shared by the
 * per-target F64 helpers.
 *
 * ceil(), floor() and trunc() return NaN inputs unchanged; WebAssembly requires
 * an arithmetic (quiet) NaN, so NaNs are quietened by adding 0.
 */
trait FloatOps
{
    public static function min(float $a, float $b): float
    {
        if (is_nan($a) || is_nan($b)) {
            return $a + $b;
        }
        if ($a === $b) {
            // distinguishes -0.0 from +0.0 (1 / -0.0 is -INF)
            return fdiv(1.0, $a) < 0 ? $a : $b;
        }

        return $a < $b ? $a : $b;
    }

    public static function max(float $a, float $b): float
    {
        if (is_nan($a) || is_nan($b)) {
            return $a + $b;
        }
        if ($a === $b) {
            return fdiv(1.0, $a) < 0 ? $b : $a;
        }

        return $a > $b ? $a : $b;
    }

    public static function ceil(float $x): float
    {
        return is_nan($x) ? $x + 0.0 : ceil($x);
    }

    public static function floor(float $x): float
    {
        return is_nan($x) ? $x + 0.0 : floor($x);
    }

    public static function trunc(float $x): float
    {
        if (is_nan($x)) {
            return $x + 0.0;
        }

        return $x < 0 ? ceil($x) : floor($x);
    }

    /** Round to nearest, ties to even. */
    public static function nearest(float $x): float
    {
        if (is_nan($x)) {
            return $x + 0.0;
        }
        if (0.0 === $x || abs($x) >= 4503599627370496.0) {
            return $x;
        }
        $r = floor($x);
        $d = $x - $r;
        if ($d > 0.5 || (0.5 === $d && 0.0 !== fmod($r, 2.0))) {
            $r += 1.0;
        }
        if (0.0 === $r) {
            return $x < 0 ? -0.0 : 0.0;
        }

        return $r;
    }
}
