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

use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Math\AtomicOps;
use UnWasm\Runtime\Threads\Scheduler;

/**
 * The atomic read-modify-writes and waits of the threads proposal, for
 * Int32-target code: {@see \UnWasm\Runtime\Math\Target64\Atomic} with i32s as
 * signed 32-bit ints and i64s as (lo, hi) pairs, on 32-bit PHP as well.
 *
 * Narrow accesses return the old value as the low half: zero-extended for 1
 * and 2 bytes, the signed 32-bit int for 4 (whose high half generated code
 * sets to 0 for the `_u` instructions of i64). Full i64 results return the low
 * half and leave the high half in {@see I64::$regHi}.
 */
final class Atomic
{
    use AtomicOps;

    /** The read-modify-write $op of 1, 2 or 4 bytes at $ea with $v. */
    public static function rmw(string &$m, int $ea, int $bytes, int $op, int $v): int
    {
        $old = self::read($m, $ea, $bytes);
        if (4 === $bytes) {
            $new = match ($op) {
                self::ADD => I32::wrap($old + $v),
                self::SUB => I32::wrap($old - $v),
                default => self::bitwise($op, $old, $v),
            };
        } else {
            $v &= (1 << 8 * $bytes) - 1;
            $new = match ($op) {
                self::ADD => $old + $v,
                self::SUB => $old - $v,
                default => self::bitwise($op, $old, $v),
            };
        }
        self::write($m, $ea, $bytes, $new);

        return $old;
    }

    /** The read-modify-write $op of the i64 at $ea with $lo:$hi. */
    public static function rmw64(string &$m, int $ea, int $op, int $lo, int $hi): int
    {
        [$oldLo, $oldHi] = [self::read($m, $ea, 4), self::read($m, $ea + 4, 4)];
        [$newLo, $newHi] = match ($op) {
            self::ADD => [I64::add($oldLo, $oldHi, $lo, $hi), I64::$regHi],
            self::SUB => [I64::sub($oldLo, $oldHi, $lo, $hi), I64::$regHi],
            default => [self::bitwise($op, $oldLo, $lo), self::bitwise($op, $oldHi, $hi)],
        };
        self::write($m, $ea, 4, $newLo);
        self::write($m, $ea + 4, 4, $newHi);
        I64::$regHi = $oldHi;

        return $oldLo;
    }

    /**
     * Writes $replacement when the 1, 2 or 4 bytes at $ea hold $expected
     * (wrapped to their width); returns the old value.
     */
    public static function cmpxchg(string &$m, int $ea, int $bytes, int $expected, int $replacement): int
    {
        $old = self::read($m, $ea, $bytes);
        if (4 !== $bytes) {
            $expected &= (1 << 8 * $bytes) - 1;
        }
        if ($old === $expected) {
            self::write($m, $ea, $bytes, $replacement);
        }

        return $old;
    }

    /** {@see self::cmpxchg()} of an i64. */
    public static function cmpxchg64(string &$m, int $ea, int $expectedLo, int $expectedHi, int $lo, int $hi): int
    {
        [$oldLo, $oldHi] = [self::read($m, $ea, 4), self::read($m, $ea + 4, 4)];
        if ($oldLo === $expectedLo && $oldHi === $expectedHi) {
            self::write($m, $ea, 4, $lo);
            self::write($m, $ea + 4, 4, $hi);
        }
        I64::$regHi = $oldHi;

        return $oldLo;
    }

    /**
     * memory.atomic.wait32: 1 when the i32 at $ea is not $expected, else
     * waits ({@see Scheduler::wait()}) for the i64 timeout $timeoutLo:$timeoutHi
     * (nanoseconds; negative: none).
     */
    public static function wait32(Memory $memory, int $ea, int $expected, int $timeoutLo, int $timeoutHi): int
    {
        if (!$memory->shared) {
            throw Trap::waitOnUnsharedMemory();
        }
        if (self::read($memory->bytes, $ea, 4) !== $expected) {
            return 1;
        }

        return Scheduler::wait($memory, $ea, self::timeout($timeoutLo, $timeoutHi));
    }

    /** memory.atomic.wait64, as {@see self::wait32()}. */
    public static function wait64(Memory $memory, int $ea, int $expectedLo, int $expectedHi, int $timeoutLo, int $timeoutHi): int
    {
        if (!$memory->shared) {
            throw Trap::waitOnUnsharedMemory();
        }
        if (self::read($memory->bytes, $ea, 4) !== $expectedLo || self::read($memory->bytes, $ea + 4, 4) !== $expectedHi) {
            return 1;
        }

        return Scheduler::wait($memory, $ea, self::timeout($timeoutLo, $timeoutHi));
    }

    /** A timeout in nanoseconds, null for none (negative). */
    private static function timeout(int $lo, int $hi): ?float
    {
        return $hi < 0 ? null : $hi * 4294967296.0 + I32::toU32($lo);
    }

    /** 1 or 2 bytes zero-extended, 4 as a signed 32-bit int. */
    private static function read(string $m, int $ea, int $bytes): int
    {
        if (1 === $bytes) {
            return ord($m[$ea]);
        }
        $value = unpack(2 === $bytes ? 'v' : 'V', $m, $ea);
        assert(is_array($value) && is_int($value[1]));

        return 2 === $bytes ? $value[1] : I32::fromU32($value[1]);
    }
}
