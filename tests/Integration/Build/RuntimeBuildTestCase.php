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

namespace UnWasm\Tests\Integration\Build;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnWasm\Compiler\Build\CompilerBuild;
use UnWasm\Tests\TestBuild;
use UnWasm\Tests\Wabt;

/**
 * The compiler's builds in a runtime produce what the native compiler produces:
 * the library build ("lib", the production one, without `.wast` support) and
 * the WASI build ("app").
 */
abstract class RuntimeBuildTestCase extends TestCase
{
    abstract protected static function compiler(string $build): CompilerBuild;

    protected function setUp(): void
    {
        Wabt::testDriver();
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function requests(): iterable
    {
        $module = '(module (memory 1) (func (export "f") (param i64 i32) (result i64)
            (i64.add (local.get 0) (i64.load (local.get 1)))))';
        foreach (['app', 'lib'] as $build) {
            yield "module, $build" => [$build, ['compile', '--class', 'Ns\\Mod'], $module];
            yield "module, int32, $build" => [$build, ['compile', '--class', 'Ns\\Mod', '--target', 'int32'], $module];
            yield "invalid module, $build" => [$build, ['compile'], '(module (func (result i32)))'];
            // the version, which keys what they compile (CompilerBuild::version())
            yield "version, $build" => [$build, ['version'], ''];
        }
        $spec = dirname(__DIR__, 2).'/spec/3.0/test/core';
        yield 'br_table.wast, app' => ['app', ['wast', '--namespace', 'T\\br_table'], (string) file_get_contents("$spec/br_table.wast")];
    }

    /** @param list<string> $args */
    #[DataProvider('requests')]
    public function testMatchesTheNativeCompiler(string $build, array $args, string $input): void
    {
        self::assertSame(TestBuild::outcome(TestBuild::get(), $args, $input), TestBuild::outcome(static::compiler($build), $args, $input));
    }

    public function testServesRequestsFromOneProcess(): void
    {
        $compiler = static::compiler('lib');
        $module = '(module (func (export "f")))';

        self::assertSame($compiler->run(['compile', '--class', 'A\\B'], $module), $compiler->run(['compile', '--class', 'A\\B'], $module));
        self::assertStringStartsWith('error: ', TestBuild::outcome($compiler, ['compile'], '(module'));
        self::assertStringContainsString('class B', $compiler->run(['compile', '--class', 'A\\B'], $module), 'after an error');
    }
}
