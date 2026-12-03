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

namespace UnWasm\Tests\Unit\Compiler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;

#[CoversClass(CompileOptions::class)]
final class CompileOptionsTest extends TestCase
{
    public function testDefaults(): void
    {
        self::assertSame(
            ['--target', Platform::host()->bestTarget()->value, '--dispatch-depth', '512'],
            (new CompileOptions())->toArgs(),
        );
    }

    public function testRefusesANegativeDispatchDepth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CompileOptions(dispatchDepth: -1);
    }

    public function testPassesEveryOption(): void
    {
        self::assertSame(
            ['--target', 'int32', '--dispatch-depth', '8', '--indent'],
            (new CompileOptions(Target::Int32, 8, true))->toArgs(),
        );
    }
}
