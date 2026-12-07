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
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Engine\Command;
use UnWasm\Engine\Engine;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Engine\WasmtimeEngine;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Tests\TestCompiler;
use UnWasm\Tests\TestWasmtime;

/**
 * The official WASI testsuite: its prebuilt wasm32-wasip1 programs in C, Rust
 * and AssemblyScript (the tests/wasi-testsuite submodule, of which
 * tests/checkout-suites.sh leaves out the unused wasm32-wasip3 programs). Each
 * program runs in every engine (PhpEngine on both targets, WasmtimeEngine) with
 * the arguments, environment and preopened directory (a fresh copy) its JSON
 * file asks for; the exit status and stdout must match. Each test runs in its
 * own process: PHP cannot unload classes, and the compiled programs together
 * exceed memory_limit.
 */
#[RunTestsInSeparateProcesses]
final class WasiConformanceTest extends TestCase
{
    private const SUITE_DIR = __DIR__.'/../wasi-testsuite/tests';

    /**
     * Tests that cannot pass in pure PHP.
     *
     * @var array<string, string> name => reason
     */
    private const PHP_EXPECTED_FAILURES = [
        'fd_filestat_set' => 'touch() sets whole seconds; the test sets nanoseconds',
        'path_filestat' => 'touch() sets whole seconds; the test sets nanoseconds',
        'symlink_filestat' => 'PHP cannot set the times of a symlink itself (no lutimes)',
        'path_link' => "PHP's link() resolves the source, so a symlink loop cannot be hard-linked",
    ];

    /**
     * Tests the i686 build of Wasmtime fails on some hosts (WSL2, not GitHub's
     * runners; the x86-64 build passes them everywhere): skipped where they
     * fail.
     *
     * @var array<string, string> name => reason
     */
    private const WASMTIME_I686_HOST_FAILURES = [
        'pwrite-with-append' => 'on this host, the i686 Wasmtime build mishandles writes to a file opened with O_APPEND',
        'fd_flags_set' => 'on this host, the i686 Wasmtime build mishandles writes to a file opened with O_APPEND',
    ];

    /** @return iterable<string, array{string, string}> */
    public static function programs(): iterable
    {
        foreach (glob(self::SUITE_DIR.'/*/testsuite/wasm32-wasip1/*.wasm') ?: [] as $wasm) {
            $language = basename(dirname($wasm, 3));
            foreach (['int64', 'int32', 'wasmtime'] as $engine) {
                yield "$language/".basename($wasm, '.wasm')." [$engine]" => [$engine, $wasm];
            }
        }
    }

    public function testSuiteIsPresent(): void
    {
        $programs = iterator_count(self::programs()) / 3;
        if (0 === $programs) {
            self::markTestSkipped('WASI testsuite not checked out: run tests/checkout-suites.sh');
        }
        self::assertGreaterThan(50, $programs);
    }

    #[DataProvider('programs')]
    public function testProgram(string $engine, string $wasm): void
    {
        $name = basename($wasm, '.wasm');
        $configFile = dirname($wasm)."/$name.json";
        /** @var array{args?: list<string>, env?: array<string, string>, root?: string, stdout?: string, exit_code?: int} $config */
        $config = is_file($configFile) ? json_decode((string) file_get_contents($configFile), true, flags: JSON_THROW_ON_ERROR) : [];

        $root = null;
        $filesystem = new Filesystem();
        if (isset($config['root'])) {
            $root = sys_get_temp_dir().'/unwasm-wasi-'.bin2hex(random_bytes(6));
            $filesystem->mirror(dirname($wasm).'/'.$config['root'], $root);
        }
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        try {
            $code = self::engine($engine)->run((string) file_get_contents($wasm), new Command(
                args: ["$name.wasm", ...($config['args'] ?? [])],
                env: $config['env'] ?? [],
                preopens: null === $root ? [] : ['/' => $root],
                stdin: '',  // the programs expect all three standard streams
                stdout: $stdout,
                stderr: $stderr,
            ));
        } finally {
            if (null !== $root) {
                $filesystem->remove($root);
            }
        }
        rewind($stdout);
        rewind($stderr);
        [$stdout, $stderr] = [stream_get_contents($stdout), stream_get_contents($stderr)];

        $passed = $code === ($config['exit_code'] ?? 0) && (!isset($config['stdout']) || $stdout === $config['stdout']);
        if ('wasmtime' !== $engine && isset(self::PHP_EXPECTED_FAILURES[$name])) {
            self::assertFalse($passed, "$name passes now: remove it from the expected failures");
            self::markTestSkipped('expected failure: '.self::PHP_EXPECTED_FAILURES[$name]);
        }
        if ('wasmtime' === $engine && !$passed && isset(self::WASMTIME_I686_HOST_FAILURES[$name])
            && str_starts_with((string) Wasmtime::hostPlatform(), 'i686-')) {
            self::markTestSkipped(self::WASMTIME_I686_HOST_FAILURES[$name]);
        }
        self::assertSame($config['exit_code'] ?? 0, $code, "exit status\n$stderr");
        if (isset($config['stdout'])) {
            self::assertSame($config['stdout'], $stdout, 'stdout');
        }
    }

    private static function engine(string $name): Engine
    {
        if ('wasmtime' === $name) {
            return new WasmtimeEngine(TestWasmtime::get());
        }
        $target = Target::from($name);
        if (!Platform::host()->supports($target)) {
            self::markTestSkipped("the {$target->value} target does not run on this PHP build");
        }

        return TestCompiler::get()->phpEngine($target);
    }
}
