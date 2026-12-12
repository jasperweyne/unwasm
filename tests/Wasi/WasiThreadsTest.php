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

namespace UnWasm\Tests\Wasi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Runtime\Threads\Scheduler;
use UnWasm\Tests\TestCompiler;
use UnWasm\Wasi\Limits;
use UnWasm\Wasi\Wasi;
use UnWasm\Wasi\WasiThreads;

/**
 * wasi-threads: commands whose threads are instances of their module, sharing
 * the memory the host creates.
 */
final class WasiThreadsTest extends TestCase
{
    /** The imports and export of a wasi-threads module. */
    private const PRELUDE = <<<'WAT'
          (import "wasi" "thread-spawn" (func $spawn (param i32) (result i32)))
          (import "wasi_snapshot_preview1" "proc_exit" (func $exit (param i32)))
          (import "wasi_snapshot_preview1" "sched_yield" (func $yield (result i32)))
          (import "env" "memory" (memory 1 1 shared))
          (export "memory" (memory 0))
        WAT;

    /** @return iterable<string, array{Target}> */
    public static function targets(): iterable
    {
        yield 'int64' => [Target::Int64];
        yield 'int32' => [Target::Int32];
    }

    protected function tearDown(): void
    {
        Scheduler::reset();
    }

    #[DataProvider('targets')]
    public function testThreadsHaveTheirOwnInstance(Target $target): void
    {
        [$wasi, $instance] = self::instantiate($target, null, file: __DIR__.'/fixtures/threads.wat');

        self::assertSame(55, $wasi->start($instance));
        $memory = $instance->export('memory');
        self::assertInstanceOf(Memory::class, $memory);
        // each thread's global held its id
        self::assertSame(pack('V*', ...range(1, 10)), $memory->load(12, 40));
    }

    #[DataProvider('targets')]
    public function testProcExitInAThreadEndsTheProcess(Target $target): void
    {
        [$wasi, $instance] = self::instantiate($target, <<<'WAT'
              (func (export "wasi_thread_start") (param i32 i32) (call $exit (i32.const 3)))
              (func (export "_start")
                (drop (call $spawn (i32.const 0)))
                (drop (memory.atomic.wait32 (i32.const 0) (i32.const 0) (i64.const -1))))
            WAT);

        self::assertSame(3, $wasi->start($instance));
    }

    #[DataProvider('targets')]
    public function testATrapInAThreadEndsTheProcess(Target $target): void
    {
        [$wasi, $instance] = self::instantiate($target, <<<'WAT'
              (func (export "wasi_thread_start") (param i32 i32) unreachable)
              (func (export "_start")
                (drop (call $spawn (i32.const 0)))
                (drop (call $yield))
                (call $exit (i32.const 0)))
            WAT);

        $this->expectException(Trap::class);
        $this->expectExceptionMessage('unreachable');
        $wasi->start($instance);
    }

    /** Threads run when the main thread lets them, and end with it. */
    #[DataProvider('targets')]
    public function testThreadsEndWithTheMainThread(Target $target): void
    {
        [$wasi, $instance] = self::instantiate($target, <<<'WAT'
              (func (export "wasi_thread_start") (param i32 i32)
                (drop (i32.atomic.rmw.add (i32.const 0) (i32.const 1))))
              (func (export "_start")
                (drop (call $spawn (i32.const 0)))
                (drop (call $spawn (i32.const 0)))
                (if (i32.atomic.load (i32.const 0)) (then unreachable))
                (drop (call $yield))
                (i32.atomic.store (i32.const 4) (i32.atomic.load (i32.const 0)))
                (drop (call $spawn (i32.const 0))))
            WAT);

        self::assertSame(0, $wasi->start($instance));
        $memory = $instance->export('memory');
        self::assertInstanceOf(Memory::class, $memory);
        Scheduler::run();
        // two ran on sched_yield, the third never
        self::assertSame(pack('V2', 2, 2), $memory->load(0, 8));
    }

    #[DataProvider('targets')]
    public function testSpawnFailsPastTheLimit(Target $target): void
    {
        [$wasi, $instance] = self::instantiate($target, <<<'WAT'
              (func (export "wasi_thread_start") (param i32 i32))
              (func (export "_start")
                (drop (call $spawn (i32.const 0)))
                (drop (call $spawn (i32.const 0)))
                (call $exit (i32.sub (i32.const 0) (call $spawn (i32.const 0)))))
            WAT, new Limits(threads: 2));

        self::assertSame(6, $wasi->start($instance), 'EAGAIN');
    }

    #[DataProvider('targets')]
    public function testAThreadModuleExportsItsStart(Target $target): void
    {
        $this->expectException(LinkException::class);
        $this->expectExceptionMessage('wasi_thread_start');
        self::instantiate($target, '(func (export "_start"))');
    }

    public function testOnlyModulesSpawningThreadsGetThem(): void
    {
        $class = TestCompiler::get()->module('(module (import "env" "memory" (memory 1 1 shared)))', Target::Int32);

        self::assertFalse(WasiThreads::provide(new Linker(), $class));
    }

    /**
     * A module of PRELUDE and $body (or the module in $file), instantiated for
     * wasi-threads.
     *
     * @return array{Wasi, CompiledModule}
     */
    private static function instantiate(Target $target, ?string $body, ?Limits $limits = null, ?string $file = null): array
    {
        self::needs($target);
        $wat = null !== $file ? (string) file_get_contents($file) : '(module '.self::PRELUDE.$body.')';
        $class = TestCompiler::get()->module($wat, $target);
        $wasi = new Wasi();
        $linker = new Linker();
        $linker->register(Wasi::MODULE, $wasi);
        self::assertTrue(WasiThreads::provide($linker, $class, $limits));

        return [$wasi, $linker->instantiate($class)];
    }

    private static function needs(Target $target): void
    {
        if (!Platform::host()->supports($target)) {
            self::markTestSkipped("the {$target->value} target does not run on this PHP build");
        }
    }
}
