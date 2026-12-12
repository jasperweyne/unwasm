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

use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Platform;

/**
 * A linear memory, stored as a binary string.
 *
 * Generated code binds a reference to $bytes, so memories shared between
 * modules see each other's writes and growth. Every memory is a string,
 * whatever the compile options, so any module can import any other's, of either
 * target. Host code uses load() and store(), which check bounds.
 *
 * Rejected alternatives: an array of words (plain or SplFixedArray) was faster
 * for aligned accesses in microbenchmarks, but slower for bytes, unaligned and
 * bulk accesses, took several times the RAM, gained little on real code and
 * would tie a shared memory's layout to the target. A php://temp stream (to get
 * around memory_limit) could not be imported by string-backed code and was far
 * slower.
 */
final class Memory
{
    private const PAGE_SIZE = 65536;

    /** The maximum number of pages of a 32-bit memory. */
    private const MAX_PAGES = 65536;

    /**
     * Each byte value as a one-byte string: what generated code writes, through
     * a local copy, instead of calling chr() (an internal call). Filled by the
     * first memory, as code only writes bytes to one.
     *
     * @var list<string>
     */
    public static array $chr = [];

    /**
     * The byte value of each one-byte string, the inverse of $chr: what
     * generated code reads instead of calling ord(). Its keys "0" to "9" are
     * ints, which a lookup by string finds too.
     *
     * @var array<int|string, int>
     */
    public static array $ord = [];

    public string $bytes;

    /**
     * @param bool $is64   a 64-bit memory (memory64): addresses and sizes are i64
     * @param bool $shared shared between threads (the threads proposal), which
     *                     needs a maximum; only shared memories can be waited
     *                     on
     */
    public function __construct(
        int $minimum,
        public readonly ?int $maximum = null,
        public readonly bool $is64 = false,
        public readonly bool $shared = false,
    ) {
        if ($shared && null === $maximum) {
            throw new \InvalidArgumentException('a shared memory needs a maximum');
        }
        if (!self::canAllocate($minimum * self::PAGE_SIZE)) {
            throw new LinkException(sprintf('Allocating %d memory pages would exceed memory_limit', $minimum));
        }
        $this->bytes = str_repeat("\0", $minimum * self::PAGE_SIZE);
        if ([] === self::$chr) {
            self::$chr = array_map(chr(...), range(0, 255));
            self::$ord = array_flip(self::$chr);
        }
    }

    /** Current size in pages. */
    public function size(): int
    {
        return intdiv(strlen($this->bytes), self::PAGE_SIZE);
    }

    /**
     * Grows the memory by $delta pages. The count is unsigned: negative values
     * (the upper half on 32-bit PHP) can never be satisfied.
     *
     * @return int The previous size in pages, or -1 when growing is not
     *             possible
     */
    public function grow(int $delta): int
    {
        if ($delta < 0) {
            return -1;
        }
        $old = $this->size();
        $new = $old + $delta;

        if ($new > ($this->maximum ?? self::MAX_PAGES) || !self::canAllocate($delta * self::PAGE_SIZE)) {
            return -1;
        }
        if ($delta > 0) {
            $this->bytes .= str_repeat("\0", $delta * self::PAGE_SIZE);
        }

        return $old;
    }

    /**
     * memory.fill: sets $count bytes to the low byte of $value. Offsets and
     * counts are unsigned (negative on 32-bit PHP: always out of bounds).
     */
    public function fill(int $dest, int $value, int $count): void
    {
        self::check($dest, $count, strlen($this->bytes));
        $this->write($dest, str_repeat(chr($value & 255), $count));
    }

    /**
     * Checks that $count bytes at $offset are in bounds, for host functions,
     * without copying them. Traps when not.
     */
    public function checkBounds(int $offset, int $count): void
    {
        self::check($offset, $count, strlen($this->bytes));
    }

    /** memory.init: copies $count bytes of a data segment. */
    public function init(string $segment, int $dest, int $src, int $count): void
    {
        self::check($dest, $count, strlen($this->bytes));
        self::check($src, $count, strlen($segment));
        $this->write($dest, substr($segment, $src, $count));
    }

    /**
     * Writes bytes at an offset (bounds already checked). Writes of up to 1/16
     * of the memory go byte by byte, in place: substr_replace() builds a new
     * string, at a cost in proportion to the whole memory, which made programs
     * that copy small blocks often (memcpy is memory.copy) quadratic.
     */
    private function write(int $offset, string $data): void
    {
        $count = strlen($data);
        $bytes = &$this->bytes;
        if ($count * 16 >= strlen($bytes)) {
            $bytes = substr_replace($bytes, $data, $offset, $count);

            return;
        }
        for ($i = 0; $i < $count; ++$i) {
            $bytes[$offset + $i] = $data[$i];
        }
    }

    /** memory.copy: copies $count bytes from $source (possibly this memory). */
    public function copyFrom(self $source, int $dest, int $src, int $count): void
    {
        self::check($dest, $count, strlen($this->bytes));
        self::check($src, $count, strlen($source->bytes));
        // the copy is taken first, so overlapping ranges are handled
        $this->write($dest, substr($source->bytes, $src, $count));
    }

    /**
     * Reads $count bytes at $offset, for host functions. Traps when the range
     * is out of bounds (negative values included).
     */
    public function load(int $offset, int $count): string
    {
        self::check($offset, $count, strlen($this->bytes));

        return substr($this->bytes, $offset, $count);
    }

    /**
     * Writes bytes at $offset, for host functions. Traps when out of bounds.
     */
    public function store(int $offset, string $data): void
    {
        self::check($offset, strlen($data), strlen($this->bytes));
        $this->write($offset, $data);
    }

    /** Traps unless [$offset, $offset + $count) lies within [0, $size). */
    private static function check(int $offset, int $count, int $size): void
    {
        if ($offset < 0 || $count < 0 || $offset + $count > $size) {
            throw Trap::memoryOutOfBounds();
        }
    }

    /**
     * Whether allocating $bytes more bytes stays within PHP's memory_limit (a
     * float when the size exceeds the int range of 32-bit PHP). The limit is
     * read on every call, as a host may change it at runtime.
     */
    public static function canAllocate(int|float $bytes): bool
    {
        if ($bytes > \PHP_INT_MAX - 2 * self::PAGE_SIZE) {
            return false;
        }
        $limit = Platform::memoryLimit();

        return $limit < 0 || memory_get_usage() + $bytes + self::PAGE_SIZE < $limit;
    }
}
