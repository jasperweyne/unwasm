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

namespace UnWasm\Tests\Integration\Engine;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnWasm\Engine\Command;
use UnWasm\Engine\Engine;
use UnWasm\Engine\NodeEngine;
use UnWasm\Engine\PhpEngine;
use UnWasm\Engine\PipeModuleInstance;
use UnWasm\Engine\WasmtimeEngine;
use UnWasm\Tests\TestCompiler;
use UnWasm\Tests\TestNode;
use UnWasm\Tests\TestWasmtime;
use UnWasm\Tests\Wabt;
use UnWasm\Wasi\ProcExit;

/**
 * Instances with WASI, alike in every engine: the command line given, proc_exit
 * as a ProcExit, and no commands.
 */
#[CoversClass(PhpEngine::class)]
#[CoversClass(WasmtimeEngine::class)]
#[CoversClass(NodeEngine::class)]
#[CoversClass(PipeModuleInstance::class)]
final class InstantiateTest extends TestCase
{
    private const WAT = <<<'WAT'
        (module
          (import "wasi_snapshot_preview1" "args_sizes_get" (func $sizes (param i32 i32) (result i32)))
          (import "wasi_snapshot_preview1" "proc_exit" (func $exit (param i32)))
          (memory (export "memory") 1)
          (func (export "argc") (result i32)
            (drop (call $sizes (i32.const 0) (i32.const 4)))
            (i32.load (i32.const 0)))
          (func (export "quit") (param i32) (call $exit (local.get 0)))
          %s)
        WAT;

    private const FUNCTIONS = ['argc' => [[], ['i32']], 'quit' => [['i32'], []]];

    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'php' => ['php'];
        yield 'wasmtime' => ['wasmtime'];
        yield 'node' => ['node'];
    }

    #[DataProvider('engines')]
    public function testGivesTheModuleItsCommandLine(string $engine): void
    {
        $lib = self::engine($engine)->instantiate(self::module(), new Command(['lib', 'a', 'b']), self::FUNCTIONS);

        self::assertSame([3], $lib->call('argc'));
        self::assertNull($lib->exitCode());
    }

    #[DataProvider('engines')]
    public function testCallsTheExportedFunctionsWhenNoneAreDeclared(string $engine): void
    {
        $lib = self::engine($engine)->instantiate(self::module(), new Command(['lib', 'a']));

        self::assertSame([2], $lib->call('argc'));
    }

    #[DataProvider('engines')]
    public function testEndsACallToProcExitWithAProcExit(string $engine): void
    {
        $lib = self::engine($engine)->instantiate(self::module(), functions: self::FUNCTIONS);

        try {
            $lib->call('quit', 7);
            self::fail('no ProcExit');
        } catch (ProcExit $exit) {
            self::assertSame(7, $exit->exitCode);
        }
        // the next call gets a fresh instance (in a process) or the same one (in PHP)
        self::assertSame([1], $lib->call('argc'));
    }

    #[DataProvider('engines')]
    public function testRefusesACommandModule(string $engine): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('the module is a command');
        self::engine($engine)->instantiate(self::module('(func (export "_start"))'), functions: ['_start' => [[], []]]);
    }

    /** @return iterable<string, array{string}> */
    public static function processEngines(): iterable
    {
        yield 'wasmtime' => ['wasmtime'];
        yield 'node' => ['node'];
    }

    #[DataProvider('processEngines')]
    public function testGivesAnInstanceInAProcessNoStandardStreams(string $engine): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::engine($engine)->instantiate(self::module(), new Command(stdout: \STDOUT), self::FUNCTIONS);
    }

    private static function engine(string $name): Engine
    {
        if ('php' !== $name) {
            Wabt::testDriver();
        }

        return match ($name) {
            'php' => TestCompiler::get()->phpEngine(),
            'wasmtime' => new WasmtimeEngine(TestWasmtime::get()),
            default => new NodeEngine(TestNode::get()),
        };
    }

    /** The module in the binary format, which every engine takes. */
    private static function module(string $start = ''): string
    {
        return Wabt::binary(sprintf(self::WAT, $start));
    }
}
