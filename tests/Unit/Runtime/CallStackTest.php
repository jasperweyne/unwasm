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

/**
 * The default limit; the trap past it is tested by the spec suites
 * (assert_exhaustion).
 */
#[CoversClass(CallStack::class)]
final class CallStackTest extends TestCase
{
    public function testDefaultsToAQuarterOfTheMemoryLimit(): void
    {
        self::assertSame((128 << 20) / 16, CallStack::defaultLimit(512 << 20));
    }

    public function testAssumesPhpsDefaultMemoryLimitWhenUnlimited(): void
    {
        self::assertSame((32 << 20) / 16, CallStack::defaultLimit(-1));
    }
}
