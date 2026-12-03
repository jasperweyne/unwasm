<?php

/*
 * Copyright 2021-2026 Jasper Weyne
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

namespace UnWasm\Runtime\Extern;

use UnWasm\Runtime\Exception\Trap;

/**
 * A table of references (funcref: FuncRef|null, externref: mixed).
 *
 * Indices and counts are unsigned values passed as ints; generated code passes
 * a negative int for a value too large for the host (2^31 or more on 32-bit PHP,
 * 2^63 or more for a 64-bit table), which is always out of bounds.
 */
final class Table
{
    /** Most elements a table may grow to (as in browser engines). */
    private const MAX_SIZE = 10_000_000;

    /** @var array<int, mixed> indices 0 to size - 1 */
    public array $elements;

    public function __construct(
        public readonly string $type,
        int $minimum,
        public readonly ?int $maximum = null,
        mixed $init = null,
        /** A 64-bit table (memory64 proposal): indices and sizes are i64. */
        public readonly bool $is64 = false,
    ) {
        $this->elements = $minimum > 0 ? array_fill(0, $minimum, $init) : [];
    }

    public function get(int $index): mixed
    {
        if ($index < 0 || $index >= count($this->elements)) {
            throw Trap::tableOutOfBounds();
        }

        return $this->elements[$index];
    }

    public function set(int $index, mixed $value): void
    {
        if ($index < 0 || $index >= count($this->elements)) {
            throw Trap::tableOutOfBounds();
        }
        $this->elements[$index] = $value;
    }

    public function size(): int
    {
        return count($this->elements);
    }

    /**
     * Grows the table by $delta elements set to $init.
     *
     * @return int The previous size, or -1 when growing is not possible
     */
    public function grow(int $delta, mixed $init): int
    {
        $old = count($this->elements);
        if ($delta < 0 || $old + $delta > min($this->maximum ?? self::MAX_SIZE, self::MAX_SIZE)) {
            return -1;
        }
        for ($i = 0; $i < $delta; ++$i) {
            $this->elements[] = $init;
        }

        return $old;
    }

    public function fill(int $index, mixed $value, int $count): void
    {
        $this->check($index, $count, count($this->elements));
        for ($i = 0; $i < $count; ++$i) {
            $this->elements[$index + $i] = $value;
        }
    }

    /**
     * table.copy: copies $count elements from $source (possibly this table).
     */
    public function copyFrom(self $source, int $dest, int $src, int $count): void
    {
        $this->check($dest, $count, count($this->elements));
        $this->check($src, $count, count($source->elements));
        $values = array_slice($source->elements, $src, $count);
        array_splice($this->elements, $dest, $count, $values);
    }

    /**
     * table.init: copies $count references of an element segment.
     *
     * @param list<mixed> $segment
     */
    public function init(array $segment, int $dest, int $src, int $count): void
    {
        $this->check($dest, $count, count($this->elements));
        $this->check($src, $count, count($segment));
        array_splice($this->elements, $dest, $count, array_slice($segment, $src, $count));
    }

    /** Traps unless [$offset, $offset + $count) lies within [0, $size). */
    private function check(int $offset, int $count, int $size): void
    {
        if ($offset < 0 || $count < 0 || $offset + $count > $size) {
            throw Trap::tableOutOfBounds();
        }
    }
}
