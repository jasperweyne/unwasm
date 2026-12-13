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

namespace UnWasm\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Compiler\Build\CompilerBuild;
use UnWasm\Compiler\Build\NativeBuild;
use UnWasm\Compiler\CompileException;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Compiler\Compiler;
use UnWasm\Compiler\Precision;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Tests\TestBuild;
use UnWasm\Workspace;

#[CoversClass(Compiler::class)]
final class CompilerTest extends TestCase
{
    private const WAT = '(module (func (export "mul") (param i64 i64) (result i64) (i64.mul (local.get 0) (local.get 1))))';

    public function testNoticesWhenOpcacheIsDisabled(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $notices = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ('notice' === $level) {
                    $this->notices[] = (string) $message;
                }
            }
        };
        $compiler = new Compiler(TestBuild::get(), new CompileOptions(Target::Int32), $logger, Workspace::memory());
        self::assertSame([], $logger->notices, 'nothing compiled yet');

        $compiler->load('(module (func (export "notice")))');
        self::assertCount(Platform::host()->opcache ? 0 : 1, $logger->notices);
    }

    public function testCompilesWithTheFastestCompilerByDefault(): void
    {
        if (null === NativeBuild::find()) {
            self::markTestSkipped('needs the native compiler');
        }
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $builds = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->builds[] = $context['build'] ?? null;
            }
        };

        (new Compiler(logger: $logger, workspace: Workspace::memory()))->load('(module (func (export "f")))');
        self::assertContains('NativeBuild', $logger->builds);
    }

    public function testCompilesOnceAndLoadsFromTheStore(): void
    {
        $native = TestBuild::get();
        $compiler = new class($native) implements CompilerBuild {
            public int $runs = 0;

            public function __construct(private readonly CompilerBuild $inner)
            {
            }

            public function run(array $args, string $input): string
            {
                ++$this->runs;

                return $this->inner->run($args, $input);
            }

            public function version(): string
            {
                return $this->inner->version();
            }
        };
        $items = new ArrayAdapter();
        $cache = new Psr16Cache($items);
        // the int32 target runs everywhere; i64 values cross in host form
        $options = new CompileOptions(Target::Int32);
        $class = (new Compiler($compiler, $options, workspace: new Workspace($cache)))->load(self::WAT);
        self::assertSame(-6, (new Linker())->instantiate($class)->invoke('mul', 2, -3));
        self::assertSame(1, $compiler->runs);
        self::assertCount(1, $items->getValues());

        // same module, new compiler on the same values: no compilation
        self::assertSame($class, (new Compiler($compiler, $options, workspace: new Workspace($cache)))->load(self::WAT));
        self::assertSame(1, $compiler->runs);
    }

    public function testAppliesPrecisionSettings(): void
    {
        $native = TestBuild::get();
        // 2^24 + 1 is not an f32: exact arithmetic rounds it back to 2^24
        $wat = '(module (func (export "f") (param f32) (result f32) (f32.add (local.get 0) (f32.const 1))))';
        $workspace = Workspace::memory();
        $exact = (new Compiler($native, new CompileOptions(Target::Int32), workspace: $workspace))->load($wat);
        $fast = (new Compiler($native, new CompileOptions(Target::Int32, precision: Precision::fast()), workspace: $workspace))->load($wat);

        self::assertNotSame($exact, $fast, 'the settings are part of the class name');
        $linker = new Linker();
        self::assertSame(16777216.0, $linker->instantiate($exact)->invoke('f', 16777216.0));
        self::assertSame(16777217.0, $linker->instantiate($fast)->invoke('f', 16777216.0));
    }

    public function testKeepsChunksThatLoadWhenTheirFunctionsAreFirstCalled(): void
    {
        $dir = sys_get_temp_dir().'/unwasm-chunks-'.bin2hex(random_bytes(6));
        // a body over the chunk size (32 KiB of wasm) fills chunk 0, so the
        // exports land in chunk 1
        $wat = '(module
            (func $big (result i32) '.str_repeat('i32.const 1 drop ', 12000).' i32.const 7)
            (func (export "small") (result i32) (i32.add (call $big) (i32.const 1)))
            (func (export "const") (result i32) (i32.const 3)))';
        try {
            $class = (new Compiler(TestBuild::get(), new CompileOptions(Target::Int32), workspace: new Workspace($dir)))->load($wat);
            self::assertCount(3, glob("$dir/code/*/*.php") ?: [], 'the class and its two chunks');
            $instance = (new Linker())->instantiate($class);
            self::assertFalse(class_exists($class.'Chunk1', false), 'no function called yet');

            self::assertSame(3, $instance->invoke('const'));
            self::assertTrue(class_exists($class.'Chunk1', false));
            self::assertFalse(class_exists($class.'Chunk0', false), 'not called yet');

            self::assertSame(8, $instance->invoke('small'));
            self::assertTrue(class_exists($class.'Chunk0', false));
            self::assertFalse(class_exists($class.'Chunk0/../../x', true), 'only chunk names load');
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    public function testReportsCompileErrors(): void
    {
        $options = new CompileOptions(Target::Int32);
        $compiler = new Compiler(TestBuild::get(), $options, workspace: Workspace::memory());
        $this->expectException(CompileException::class);
        $this->expectExceptionMessage('invalid module');
        $compiler->load('(module (func (result i32)))');
    }
}
