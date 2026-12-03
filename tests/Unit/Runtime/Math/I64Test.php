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

namespace UnWasm\Tests\Unit\Runtime\Math;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\Math\Target32\I64;

/**
 * The host conversions of I64 (decimal strings, ints). Its arithmetic, as code
 * for the Int32 target uses it, is tested by the spec suites.
 */
#[CoversClass(I64::class)]
final class I64Test extends TestCase
{
    public function testConvertsDecimalsAndInts(): void
    {
        foreach (['0', '-1', '9223372036854775807', '-9223372036854775808', '4294967296', '-123456789012345'] as $decimal) {
            self::assertSame($decimal, I64::fromString($decimal)->toString());
        }
        self::assertEquals(new I64(-1, -1), I64::fromString('18446744073709551615'));
        self::assertEquals(new I64(-5, -1), I64::fromInt(-5));
        self::assertSame(-5, I64::fromInt(-5)->toInt());
    }
}
