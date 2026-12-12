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

namespace UnWasm\Tests\SelfHost;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use UnWasm\Compiler\CompileException;
use UnWasm\Compiler\PhpAppCompiler;
use UnWasm\Compiler\PhpLibCompiler;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Tests\TestCompiler;

/**
 * The self-hosted compiler (compiler.wasm transpiled to PHP, built with
 * `composer build:selfhost`) must produce exactly what the native compiler
 * produces. The production builds (var/selfhost/compiler-int64 and -int32)
 * have no `.wast` support; the testing builds (compiler-wast-int64, -int32)
 * have.
 */
final class SelfHostTest extends TestCase
{
    /** @var array<string, PhpLibCompiler|PhpAppCompiler> */
    private static array $compilers = [];

    /**
     * Requests: the compiler build ("int64" or "int32", with a "wast-" prefix
     * for the testing builds and "app-" for the WASI build), arguments and
     * input.
     *
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function requests(): iterable
    {
        $spec = dirname(__DIR__).'/spec/3.0/test/core';
        $module = '(module (memory 1) (global $g (mut i64) (i64.const -5))
            (func (export "f") (param i64 i32) (result i64 f32)
              (i64.add (local.get 0) (i64.load (local.get 1))) (f32.const nan:0x200000)))';
        yield 'module, int64' => ['int64', ['compile', '--class', 'Ns\\Mod'], $module];
        yield 'module, int32' => ['int64', ['compile', '--class', 'Ns\\Mod', '--target', 'int32'], $module];
        yield 'module, indented' => ['int64', ['compile', '--class', 'Ns\\Mod', '--indent'], $module];
        yield 'invalid module' => ['int64', ['compile'], '(module (func (result i32)))'];
        foreach (['br_table', 'call_indirect', 'bulk-memory/memory_copy'] as $path) {
            $script = basename($path);
            $args = ['wast', '--namespace', "T\\$script", '--dispatch-depth', '0'];
            yield "$script.wast" => ['wast-int64', $args, self::read("$spec/$path.wast")];
        }
        // the int32 builds of the compiler run on 32-bit PHP too
        yield 'module, int32 compiler build' => ['int32', ['compile', '--class', 'Ns\\Mod'], $module];
        $args = ['wast', '--namespace', 'T\\br_table', '--target', 'int32'];
        yield 'br_table.wast, int32 compiler build' => ['wast-int32', $args, self::read("$spec/br_table.wast")];
        // the WASI build, run as a command (with `.wast` support, as it is
        // built)
        yield 'module, app build' => ['app-int64', ['compile', '--class', 'Ns\\Mod'], $module];
        yield 'invalid module, app build' => ['app-int64', ['compile'], '(module (func (result i32)))'];
        yield 'br_table.wast, app build' => ['app-int64', ['wast', '--namespace', 'T\\br_table'], self::read("$spec/br_table.wast")];
        yield 'module, int32 app build' => ['app-int32', ['compile', '--class', 'Ns\\Mod'], $module];
        // the source id, which keys what they compile (Compiler::id())
        foreach (['int64', 'int32', 'wast-int64', 'app-int64'] as $build) {
            yield "version, $build" => [$build, ['version'], ''];
        }
    }

    /** A test input, which must be there. */
    private static function read(string $file): string
    {
        return @file_get_contents($file) ?: throw new \RuntimeException("missing test input $file");
    }

    /** @param list<string> $args */
    #[DataProvider('requests')]
    public function testMatchesTheNativeCompiler(string $build, array $args, string $input): void
    {
        self::assertSame(TestCompiler::outcome(TestCompiler::get(), $args, $input), TestCompiler::outcome(self::compiler($build), $args, $input));
    }

    public function testProductionBuildsHaveNoWastSupport(): void
    {
        $this->expectException(CompileException::class);
        $this->expectExceptionMessage('built without the `wast` feature');
        self::compiler('int64')->run(['wast', '--namespace', 'T'], '(module)');
    }

    /**
     * The bootstrap test: the self-hosted compiler compiles compiler.wasm and
     * reproduces itself byte for byte. Slow (minutes); run with
     * `--group bootstrap`.
     */
    #[Group('bootstrap')]
    public function testReproducesItself(): void
    {
        $wasm = dirname(__DIR__, 2).'/target/compiler.wasm';
        if (!is_file($wasm)) {
            self::markTestSkipped('compiler.wasm not built: run `composer build:selfhost`');
        }
        $compiler = self::compiler('int64');
        // the flags of `composer build:selfhost`
        $args = ['compile', '--class', 'UnWasm\\SelfHosted\\Int64\\Compiler', '--target', 'int64', '--fast', 'i32,f32', '--no-bounds-checks'];
        $stage2 = $compiler->run($args, (string) file_get_contents($wasm));
        // stage 1's files, as the compiler gives them (see Compiler::run())
        $files = glob(dirname($compiler->file).'/*.php') ?: [];
        natsort($files); // Compiler.php, CompilerChunk0.php, ..., CompilerChunk10.php
        $stage1 = '';
        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);
            $stage1 .= basename($file)."\0".strlen($contents)."\0$contents";
        }
        self::assertTrue($stage2 === $stage1, 'stage 2 differs from stage 1');
    }

    /**
     * A library build ("int64", "int32"), its testing build ("wast-int64", ...)
     * or the WASI build ("app-int64", ...).
     */
    private static function compiler(string $build): PhpLibCompiler|PhpAppCompiler
    {
        [$kind, $target] = str_contains($build, '-') ? explode('-', $build, 2) : ['', $build];
        $target = Target::from($target);
        if (!Platform::host()->supports($target)) {
            self::markTestSkipped("the {$target->value} compiler build does not run on this PHP build");
        }
        // each loaded compiler build takes several hundred MB, which stays for
        // the rest of the process (its code cannot be unloaded): this suite
        // runs last (phpunit.xml.dist), so it does not starve the others
        ini_set('memory_limit', '-1');

        return self::$compilers[$build] ??= match ($kind) {
            'wast' => self::testingBuild($target),
            'app' => PhpAppCompiler::bundled($target),
            default => PhpLibCompiler::bundled($target),
        }
        ?? self::markTestSkipped('self-hosted compiler not built: run `composer build:selfhost`');
    }

    /** The build with `.wast` support for a target, from var/selfhost. */
    private static function testingBuild(Target $target): ?PhpLibCompiler
    {
        $file = dirname(__DIR__, 2)."/var/selfhost/compiler-wast-{$target->value}/Compiler.php";
        $class = 'UnWasm\\SelfHosted\\Wast\\'.ucfirst($target->value).'\\Compiler';

        return is_file($file) ? new PhpLibCompiler($file, $class) : null;
    }
}
