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

namespace UnWasm\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Console\CompileOptionsInput;
use UnWasm\Runtime\Platform;

#[CoversClass(CompileOptionsInput::class)]
final class CompileOptionsInputTest extends TestCase
{
    public function testDefaultsToTheDefaultOptions(): void
    {
        self::assertEquals(new CompileOptions(), self::read([]));
        self::assertSame(Platform::host()->bestTarget(), self::read([])->target);
    }

    public function testReadsEveryOption(): void
    {
        $options = self::read(['--target' => 'int32', '--dispatch-depth' => '8', '--indent' => true, '--fast' => 'i64,f32', '--no-bounds-checks' => true]);

        self::assertSame(['--target', 'int32', '--dispatch-depth', '8', '--indent', '--fast', 'i64,f32', '--no-bounds-checks'], $options->toArgs());
        self::assertSame(['--fast', 'i32,i64,f32'], array_slice(self::read(['--fast' => 'all'])->toArgs(), 4));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalid(): iterable
    {
        yield 'target' => [['--target' => 'int16'], "unknown target 'int16': int64 or int32"];
        yield 'dispatch depth' => [['--dispatch-depth' => '-1'], "--dispatch-depth takes a number, not '-1'"];
        yield 'fast' => [['--fast' => 'i32,f64'], "unknown --fast category 'f64': i32, i64, f32 or all"];
    }

    /** @param array<string, string> $options */
    #[DataProvider('invalid')]
    public function testRefusesInvalidValues(array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::read($options);
    }

    /** @param array<string, string|bool> $options */
    private static function read(array $options): CompileOptions
    {
        $command = new Command('test');
        CompileOptionsInput::configure($command);

        return CompileOptionsInput::read(new ArrayInput($options, $command->getDefinition()));
    }
}
