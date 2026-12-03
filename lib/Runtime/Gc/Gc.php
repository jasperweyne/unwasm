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

namespace UnWasm\Runtime\Gc;

use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Math\Target32\F32;
use UnWasm\Runtime\Math\Target32\F64;
use UnWasm\Runtime\Math\Target32\I32;
use UnWasm\Runtime\Math\Target32\I64;

/**
 * GC operations that generated code calls instead of inlining: array allocation
 * and bulk operations, and the conversions between the any and extern
 * hierarchies. An extern converted to any is wrapped in a `HostRef`, an i31
 * converted to extern in an `Externalized`, so the two never mix.
 *
 * Offsets and counts are unsigned values passed as ints; a negative int (2^31
 * or more on the int32 target) is out of bounds.
 *
 * @internal
 */
final class Gc
{
    /** Bytes of PHP memory an array element is assumed to take. */
    private const ELEMENT_BYTES = 16;

    /** Element sizes in data segments, by element type code. */
    private const SIZES = ['i8' => 1, 'i16' => 2, 'i32' => 4, 'i64' => 8, 'I64' => 8, 'f32' => 4, 'f64' => 8, 'v128' => 16];

    /** array.new: $n elements set to $init. */
    public static function newArray(string $type, int $n, mixed $init): GcArray
    {
        self::allocate($n);

        return new GcArray($type, $n > 0 ? array_fill(0, $n, $init) : []);
    }

    /** array.new_data: $n elements read from a data segment at byte $offset. */
    public static function newData(string $type, string $data, int $offset, int $n, string $elem): GcArray
    {
        // the bytes are checked first: a data segment always fits in memory
        return new GcArray($type, self::read($data, $offset, $n, $elem));
    }

    /**
     * array.new_elem: $n references of an element segment.
     *
     * @param list<mixed> $segment
     */
    public static function newElem(string $type, array $segment, int $offset, int $n): GcArray
    {
        if ($offset < 0 || $n < 0 || $offset + $n > count($segment)) {
            throw Trap::tableOutOfBounds();
        }

        return new GcArray($type, array_slice($segment, $offset, $n));
    }

    /** array.fill */
    public static function fill(?GcArray $array, int $offset, mixed $value, int $n): void
    {
        $array ??= throw Trap::nullArrayReference();
        self::check($offset, $n, count($array->elements));
        array_splice($array->elements, $offset, $n, array_fill(0, $n, $value));
    }

    /** array.copy (the arrays may be the same) */
    public static function copy(?GcArray $dst, int $d, ?GcArray $src, int $s, int $n): void
    {
        $dst ??= throw Trap::nullArrayReference();
        $src ??= throw Trap::nullArrayReference();
        self::check($d, $n, count($dst->elements));
        self::check($s, $n, count($src->elements));
        array_splice($dst->elements, $d, $n, array_slice($src->elements, $s, $n));
    }

    /** array.init_data */
    public static function initData(?GcArray $array, int $d, string $data, int $s, int $n, string $elem): void
    {
        $array ??= throw Trap::nullArrayReference();
        self::check($d, $n, count($array->elements));
        array_splice($array->elements, $d, $n, self::read($data, $s, $n, $elem));
    }

    /**
     * array.init_elem.
     *
     * @param list<mixed> $segment
     */
    public static function initElem(?GcArray $array, int $d, array $segment, int $s, int $n): void
    {
        $array ??= throw Trap::nullArrayReference();
        self::check($d, $n, count($array->elements));
        if ($s < 0 || $n < 0 || $s + $n > count($segment)) {
            throw Trap::tableOutOfBounds();
        }
        array_splice($array->elements, $d, $n, array_slice($segment, $s, $n));
    }

    /**
     * any.convert_extern: an externref as an anyref. A converted anyref is
     * converted back; any other host value is wrapped (see {@see HostRef}).
     */
    public static function internalize(mixed $value): mixed
    {
        return match (true) {
            null === $value, $value instanceof GcStruct, $value instanceof GcArray => $value,
            $value instanceof Externalized => $value->value,
            default => new HostRef($value),
        };
    }

    /**
     * extern.convert_any: an anyref as an externref (see {@see Externalized}).
     */
    public static function externalize(mixed $value): mixed
    {
        return match (true) {
            is_int($value) => new Externalized($value),
            $value instanceof HostRef => $value->value,
            default => $value,
        };
    }

    /**
     * $n elements of a type (see {@see self::SIZES}) read from data at byte
     * $offset; traps when the bytes are out of bounds.
     *
     * @return list<mixed>
     */
    private static function read(string $data, int $offset, int $n, string $elem): array
    {
        $size = self::SIZES[$elem];
        if ($offset < 0 || $n < 0 || $offset + $n * $size > strlen($data)) {
            throw Trap::memoryOutOfBounds();
        }
        if (0 === $n) {
            return [];
        }
        if ('v128' === $elem) {
            return str_split(substr($data, $offset, 16 * $n), 16);
        }
        // 32-bit units for the wide types: no 64-bit unpack format on 32-bit PHP
        $format = match ($elem) {
            'i8' => 'C',
            'i16' => 'v',
            'i32', 'f32' => 'V',
            default => 'V2',
        };
        $values = [];
        for ($i = 0; $i < $n; ++$i) {
            $u = unpack($format, $data, $offset + $i * $size);
            assert(is_array($u) && is_int($u[1]));
            $lo = $u[1];
            $hi = 'V2' === $format && is_int($u[2]) ? I32::fromU32($u[2]) : 0;
            $values[] = match ($elem) {
                'i8', 'i16' => $lo,
                'i32' => I32::fromU32($lo),
                'f32' => F32::fromBits(I32::fromU32($lo)),
                'f64' => F64::fromBits(I32::fromU32($lo), $hi),
                'I64' => new I64(I32::fromU32($lo), $hi),
                default => (new I64(I32::fromU32($lo), $hi))->toInt(),
            };
        }

        return $values;
    }

    /**
     * Traps when the range [$offset, $offset + $n) is not within [0, $size).
     */
    private static function check(int $offset, int $n, int $size): void
    {
        if ($offset < 0 || $n < 0 || $offset + $n > $size) {
            throw Trap::arrayOutOfBounds();
        }
    }

    /** Traps when an array of $n elements cannot be allocated. */
    private static function allocate(int $n): void
    {
        if ($n < 0 || !Memory::canAllocate($n * self::ELEMENT_BYTES)) {
            throw new Trap(sprintf('out of memory: array of %d elements', $n));
        }
    }
}
