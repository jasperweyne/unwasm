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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use UnWasm\Compiler\NativeCompiler;
use UnWasm\Compiler\PhpAppCompiler;
use UnWasm\Compiler\PhpLibCompiler;
use UnWasm\Engine\Engine;
use UnWasm\Tests\TestCompiler;
use UnWasm\Tests\TestNode;
use UnWasm\Tests\TestWasmtime;
use UnWasm\Tests\Wabt;

/**
 * bin/unwasm, run as a process. `run` goes to Wasmtime ($UNWASM_WASMTIME, no
 * download), which runs on the host and in the 32-bit container alike: these
 * tests are about the command line, the engines have their own.
 */
#[CoversNothing]
final class CliTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../Wasi/fixtures';

    public function testRunGivesTheModuleWhatFollowsIt(): void
    {
        $process = $this->unwasm(['run', '--engine', 'wasmtime', '--no-download', '--env', 'A=b=c', self::FIXTURES.'/echo.wat', '--verbose', '-x'], 'in');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('in'.self::FIXTURES."/echo.wat\0--verbose\0-x\0A=b=c\0", $process->getOutput());
    }

    public function testRunExitsWithTheModulesStatus(): void
    {
        $process = $this->unwasm(['run', '--engine', 'wasmtime', '--no-download', '--dir', self::FIXTURES.'::/', self::FIXTURES.'/basics.wat']);
        self::assertSame(7, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame("hello\n", $process->getOutput());

        $process = $this->unwasm(['run', '--engine', 'wasmtime', '--no-download', self::FIXTURES.'/trap.wat']);
        self::assertSame(Engine::ABORT_STATUS, $process->getExitCode());
    }

    public function testRunsInNode(): void
    {
        TestNode::get();
        $module = sys_get_temp_dir().'/unwasm-cli-'.bin2hex(random_bytes(6)).'.wasm';
        file_put_contents($module, Wabt::binary((string) file_get_contents(self::FIXTURES.'/basics.wat')));
        try {
            $process = $this->unwasm(['run', '--engine', 'node', '--dir', self::FIXTURES.'::/', $module]);
        } finally {
            unlink($module);
        }

        self::assertSame(7, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame("hello\n", $process->getOutput());
    }

    #[Group('selfhost')]
    public function testRunCompilesToPhpWithTheGivenOptions(): void
    {
        $this->needsSelfHostedCompiler();
        $process = $this->unwasm(['run', '--engine', 'php', '--target', 'int32', '--dispatch-depth', '0', '--indent', '--fast', 'all', '--no-bounds-checks', '--dir', self::FIXTURES.'::/', self::FIXTURES.'/basics.wat']);

        self::assertSame(7, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame("hello\n", $process->getOutput());
    }

    #[Group('selfhost')]
    public function testRunLoadsWhatCompileStored(): void
    {
        $this->needsNativeCompiler();
        $this->needsSelfHostedCompiler();
        $store = sys_get_temp_dir().'/unwasm-cli-test-'.bin2hex(random_bytes(4));
        try {
            $process = $this->unwasm(['compile', '--workspace', $store, '--target', 'int32', self::FIXTURES.'/basics.wat']);
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $files = glob("$store/code/*.php") ?: [];
            self::assertCount(1, $files);
            touch($files[0], 1);

            $process = $this->unwasm(['run', '--engine', 'php', '--workspace', $store, '--target', 'int32', '--dir', self::FIXTURES.'::/', self::FIXTURES.'/basics.wat']);
            self::assertSame(7, $process->getExitCode(), $process->getErrorOutput());
            clearstatcache();
            self::assertSame(1, filemtime($files[0]), 'loaded, not compiled again');
            self::assertSame($files, glob("$store/code/*.php"));
        } finally {
            (new Filesystem())->remove($store);
        }
    }

    public function testCompileReportsBadInput(): void
    {
        $this->needsNativeCompiler();
        $process = $this->unwasm(['compile', '--class', 'Acme\\Program', self::FIXTURES.'/basics.wat', self::FIXTURES.'/trap.wat']);
        self::assertSame(1, $process->getExitCode());
        self::assertSame("unwasm: a class (--class, -o) is one module\n", $process->getErrorOutput());

        $process = $this->unwasm(['compile', self::FIXTURES.'/no-such-module.wasm']);
        self::assertSame(1, $process->getExitCode());
        self::assertSame('unwasm: cannot read '.self::FIXTURES."/no-such-module.wasm\n", $process->getErrorOutput());

        $module = (string) tempnam(sys_get_temp_dir(), 'unwasm-cli-test-');
        try {
            file_put_contents($module, '(module');
            $process = $this->unwasm(['compile', '--workspace', "$module.work", $module]);
            self::assertSame(1, $process->getExitCode());
            self::assertStringStartsWith('unwasm: malformed module', $process->getErrorOutput());
            self::assertSame([], glob("$module.work/code/*") ?: [], 'nothing stored');
        } finally {
            @unlink($module);
            (new Filesystem())->remove("$module.work");
        }
    }

    public function testRunReportsBadInput(): void
    {
        $process = $this->unwasm(['run', '--engine', 'nope', self::FIXTURES.'/trap.wat']);
        self::assertSame(1, $process->getExitCode());
        self::assertSame("unwasm: unknown engine 'nope': node, wasmtime, php\n", $process->getErrorOutput());

        $process = $this->unwasm(['run', '--engine', 'wasmtime', '--no-download', '--dir', self::FIXTURES.'/no-such-directory', self::FIXTURES.'/trap.wat']);
        self::assertSame(1, $process->getExitCode());
        self::assertStringStartsWith('unwasm: preopened directory', $process->getErrorOutput());

        $process = $this->unwasm(['run', '--dispatch-depth', 'deep', self::FIXTURES.'/trap.wat']);
        self::assertSame(1, $process->getExitCode());
        self::assertSame("unwasm: --dispatch-depth takes a number, not 'deep'\n", $process->getErrorOutput());
    }

    public function testCompileWritesTheClass(): void
    {
        $this->needsNativeCompiler();
        $file = sys_get_temp_dir().'/unwasm-cli-test-'.bin2hex(random_bytes(4)).'.php';
        try {
            $process = $this->unwasm(['compile', '-', '--class', 'Acme\\Program', '--target', 'int32', '-o', $file], (string) file_get_contents(self::FIXTURES.'/trap.wat'));

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertSame('', $process->getOutput());
            self::assertStringContainsString('namespace Acme;', (string) file_get_contents($file));
            self::assertStringContainsString("public const TARGET = 'int32';", (string) file_get_contents($file));
        } finally {
            @unlink($file);
        }

        $process = $this->unwasm(['compile', '--class', 'Acme\\Program', self::FIXTURES.'/trap.wat']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('namespace Acme;', $process->getOutput(), 'without -o: the standard output');
    }

    /** @param list<string> $args */
    private function unwasm(array $args, string $stdin = ''): Process
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('processes cannot be started');
        }
        $php = (new PhpExecutableFinder())->find(false) ?: self::fail('no PHP binary');
        $env = [
            'UNWASM_WASMTIME' => in_array('run', $args, true) && !in_array('node', $args, true) ? TestWasmtime::get()->path : false,
            'UNWASM_NODE' => in_array('node', $args, true) ? TestNode::get()->path : false,
        ];
        $process = new Process([$php, dirname(__DIR__, 2).'/bin/unwasm', ...$args], env: $env, input: $stdin);
        $process->run();

        return $process;
    }

    /**
     * The compiler of `run --engine php` (PhpEngine), which also names what
     * `compile` keeps, by its id: CI builds it in the selfhost job.
     */
    private function needsSelfHostedCompiler(): void
    {
        if (null === PhpLibCompiler::bundled() && null === PhpAppCompiler::bundled()) {
            self::markTestSkipped('self-hosted compiler not built: run `composer build:selfhost`');
        }
    }

    private function needsNativeCompiler(): void
    {
        TestCompiler::get(); // brings the build up to date
        if (null === NativeCompiler::find()) {
            self::markTestSkipped('the native compiler does not run here');
        }
    }
}
