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

namespace UnWasm\Wasi;

use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Math\Target32\I64;

/**
 * Conversions of values that cross the WASI ABI. Works on 32-bit PHP: u64
 * values (timestamps, sizes) are `I64` halves where they do not fit an int.
 *
 * @internal
 */
trait Abi
{
    /** The 8 little-endian bytes of a u64. */
    private static function packU64(int|I64 $value): string
    {
        if ($value instanceof I64) {
            return pack('VV', $value->lo, $value->hi);
        }

        return \PHP_INT_SIZE === 8 ? pack('P', $value) : pack('VV', $value, $value >> 31);
    }

    /**
     * unpack() of bytes known to be long enough.
     *
     * @return array<int|string, int>
     */
    private static function unpack(string $format, string $data, int $offset = 0): array
    {
        $values = unpack($format, $data, $offset);
        if (false === $values) {
            throw new WasiError(Errno::FAULT);
        }

        /** @var array<int|string, int> $values (only integer formats are used) */
        return $values;
    }

    /**
     * An i64 argument as an int (EOVERFLOW when it does not fit, on 32-bit PHP).
     */
    private static function int(int|I64 $value): int
    {
        if ($value instanceof I64) {
            return $value->fitsInt() ? $value->toInt() : throw new WasiError(Errno::OVERFLOW);
        }

        return $value;
    }

    /**
     * A copy of guest memory the guest sizes: a trap (EFAULT) when out of
     * bounds, and ENOMEM rather than a fatal error past memory_limit.
     */
    private static function guestBytes(Memory $memory, int $ptr, int $length): string
    {
        $memory->checkBounds($ptr, $length);
        if (!Memory::canAllocate($length)) {
            throw new WasiError(Errno::NOMEM);
        }

        return $memory->load($ptr, $length);
    }

    /** Nanoseconds from seconds and nanoseconds, as a u64 value. */
    private static function ns(int $seconds, int $nanos): int|I64
    {
        if (\PHP_INT_SIZE === 8) {
            return $seconds * 1_000_000_000 + $nanos;
        }

        return I64::fromString(sprintf('%d%09d', $seconds, $nanos));
    }
}
