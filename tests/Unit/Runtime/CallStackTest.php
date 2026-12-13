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

namespace UnWasm\Tests\Unit\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\CallStack;
use UnWasm\Runtime\Exception\Trap;

/**
 * The limit and the memory behind it; the trap in generated code is tested by
 * the spec suites (assert_exhaustion).
 */
#[CoversClass(CallStack::class)]
final class CallStackTest extends TestCase
{
    private string $memoryLimit;

    protected function setUp(): void
    {
        $this->memoryLimit = ini_get('memory_limit');
        CallStack::$used = 0;
        CallStack::$limit = 0;
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);
        CallStack::$used = 0;
        CallStack::$limit = 0;
    }

    public function testMovesTheLimitToTheSlotsTheMemoryLeftHolds(): void
    {
        ini_set('memory_limit', '1G');
        CallStack::$used = 1000;
        CallStack::exceeded();

        self::assertEqualsWithDelta(intdiv(CallStack::headroom(), 48), CallStack::$limit, 1 << 16);

        // passed, with the memory left as it was
        CallStack::$used = CallStack::$limit + (1 << 16);
        $this->expectException(Trap::class);
        CallStack::exceeded();
    }

    public function testTrapsWhenTheMemoryLeftIsShort(): void
    {
        // three quarters of it are taken already, with no cached chunks for
        // the budget to release
        gc_mem_caches();
        ini_set('memory_limit', (string) intdiv(memory_get_usage(true) * 4, 3));

        $this->expectException(Trap::class);
        $this->expectExceptionMessage('call stack exhausted');
        CallStack::exceeded();
    }

    public function testReleasesTheChunksPhpKeepsBeforeTrapping(): void
    {
        ini_set('memory_limit', '1G');
        $chunks = array_map(static fn (int $i): array => [$i], range(1, 2_000_000));
        unset($chunks);
        // the cached chunks leave no headroom: the limit is set where they are
        ini_set('memory_limit', (string) intdiv(memory_get_usage(true) * 4, 3));
        CallStack::$used = 1;
        CallStack::exceeded();

        self::assertGreaterThan(1, CallStack::$limit);
    }

    public function testAssumesAGibibyteWhenUnlimited(): void
    {
        ini_set('memory_limit', '-1');

        self::assertSame((3 << 28) - memory_get_usage(true), CallStack::headroom());
    }
}
