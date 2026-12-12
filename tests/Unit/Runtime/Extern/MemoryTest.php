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

namespace UnWasm\Tests\Unit\Runtime\Extern;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;

/**
 * The host side of Memory: what WASI and the engines read and write. The
 * operations compiled code uses (grow, fill, copy, init) are tested by the spec
 * suites.
 */
final class MemoryTest extends TestCase
{
    public function testLoadsAndStores(): void
    {
        $memory = new Memory(1, 3);
        self::assertSame(1, $memory->size());
        self::assertSame("\0\0", $memory->load(65534, 2));
        self::assertSame('', $memory->load(65536, 0));

        $memory->store(65532, 'abcd');
        self::assertSame('abcd', $memory->load(65532, 4));
    }

    public function testASharedMemoryNeedsAMaximum(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Memory(1, shared: true);
    }

    public function testTheByteTablesAreChrAndOrd(): void
    {
        new Memory(0);
        foreach (range(0, 255) as $byte) {
            self::assertSame(chr($byte), Memory::$chr[$byte]);
            self::assertSame($byte, Memory::$ord[chr($byte)]);
        }
    }

    /** @param \Closure(Memory): mixed $access */
    #[DataProvider('outOfBounds')]
    public function testTrapsOutOfBounds(\Closure $access): void
    {
        $memory = new Memory(1);
        try {
            $access($memory);
            self::fail('expected a trap');
        } catch (Trap) {
        }
        self::assertSame(str_repeat("\0", 16), $memory->load(65520, 16), 'nothing was written');
    }

    /** @return iterable<string, array{\Closure(Memory): mixed}> */
    public static function outOfBounds(): iterable
    {
        yield 'load past the end' => [static fn (Memory $m) => $m->load(65535, 2)];
        yield 'load at a negative offset' => [static fn (Memory $m) => $m->load(-1, 1)];
        yield 'store past the end' => [static fn (Memory $m) => $m->store(65520, str_repeat('x', 17))];
    }
}
