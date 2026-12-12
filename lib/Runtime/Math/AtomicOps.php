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
 * What the per-target Atomic helpers share: the operation codes of the
 * read-modify-writes, which generated code passes as ints, and the parts of
 * them that do not depend on the integer width.
 */
trait AtomicOps
{
    public const ADD = 0;
    public const SUB = 1;
    public const AND = 2;
    public const OR = 3;
    public const XOR = 4;
    public const XCHG = 5;

    private static function bitwise(int $op, int $a, int $b): int
    {
        return match ($op) {
            self::AND => $a & $b,
            self::OR => $a | $b,
            self::XOR => $a ^ $b,
            default => $b, // XCHG
        };
    }

    /** Writes the low $bytes bytes of $value, in place. */
    private static function write(string &$m, int $ea, int $bytes, int $value): void
    {
        for ($k = 0; $k < $bytes; ++$k) {
            $m[$ea + $k] = chr($value >> 8 * $k & 255);
        }
    }
}
