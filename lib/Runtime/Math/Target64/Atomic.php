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

use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Math\AtomicOps;
use UnWasm\Runtime\Threads\Scheduler;

/**
 * The atomic read-modify-writes and waits of the threads proposal, for
 * Int64-target code, at an address whose bounds and alignment generated code
 * has checked. Threads take turns, switching only where one waits, so an
 * atomic access is a plain one (atomic loads and stores are generated as the
 * plain ones).
 *
 * Narrow accesses (1, 2 or 4 bytes) return the old value zero-extended, as the
 * `_u` instructions do; generated code sign-extends a full i32.
 */
final class Atomic
{
    use AtomicOps;

    /** The read-modify-write $op of $bytes bytes at $ea with $v: the old value. */
    public static function rmw(string &$m, int $ea, int $bytes, int $op, int $v): int
    {
        $old = self::read($m, $ea, $bytes);
        if (8 === $bytes) {
            $new = match ($op) {
                self::ADD => I64::add($old, $v),
                self::SUB => I64::sub($old, $v),
                default => self::bitwise($op, $old, $v),
            };
        } else {
            // masked first: the narrow sum then fits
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

    /**
     * Writes $replacement when the $bytes bytes at $ea hold $expected (wrapped
     * to their width); returns the old value.
     */
    public static function cmpxchg(string &$m, int $ea, int $bytes, int $expected, int $replacement): int
    {
        $old = self::read($m, $ea, $bytes);
        if (8 !== $bytes) {
            $expected &= (1 << 8 * $bytes) - 1;
        }
        if ($old === $expected) {
            self::write($m, $ea, $bytes, $replacement);
        }

        return $old;
    }

    /**
     * memory.atomic.wait32: 1 when the i32 at $ea is not $expected, else
     * waits ({@see Scheduler::wait()}); a negative $timeout (nanoseconds) has
     * none.
     */
    public static function wait32(Memory $memory, int $ea, int $expected, int $timeout): int
    {
        if (!$memory->shared) {
            throw Trap::waitOnUnsharedMemory();
        }
        if (self::read($memory->bytes, $ea, 4) !== ($expected & 0xFFFFFFFF)) {
            return 1;
        }

        return Scheduler::wait($memory, $ea, $timeout < 0 ? null : $timeout);
    }

    /** memory.atomic.wait64, as {@see self::wait32()}. */
    public static function wait64(Memory $memory, int $ea, int $expected, int $timeout): int
    {
        if (!$memory->shared) {
            throw Trap::waitOnUnsharedMemory();
        }
        if (self::read($memory->bytes, $ea, 8) !== $expected) {
            return 1;
        }

        return Scheduler::wait($memory, $ea, $timeout < 0 ? null : $timeout);
    }

    private static function read(string $m, int $ea, int $bytes): int
    {
        if (1 === $bytes) {
            return ord($m[$ea]);
        }
        $value = unpack(match ($bytes) {
            2 => 'v',
            4 => 'V',
            default => 'P',
        }, $m, $ea);
        assert(is_array($value) && is_int($value[1]));

        return $value[1];
    }
}
