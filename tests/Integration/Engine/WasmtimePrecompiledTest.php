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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Engine\Command;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Engine\WasmtimeEngine;
use UnWasm\Tests\TestWasmtime;
use UnWasm\Workspace;

/**
 * The modules Wasmtime runs precompiled, by binary and the version kept in the
 * values of the workspace.
 */
#[CoversClass(Wasmtime::class)]
final class WasmtimePrecompiledTest extends TestCase
{
    private const CACHED = 'wasmtime 0.0.0 (cached)';

    private Workspace $workspace;

    private string $key;

    protected function setUp(): void
    {
        $this->workspace = new Workspace(sys_get_temp_dir().'/unwasm-wasmtime-test-'.bin2hex(random_bytes(4)));
        $this->key = 'unwasm.wasmtime.version.'.hash('xxh128', TestWasmtime::get()->path);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove((string) $this->workspace->path);
    }

    public function testKeepsTheVersionInTheValues(): void
    {
        $echo = (string) file_get_contents(EngineTestCase::FIXTURES.'/echo.wat');
        $this->workspace->values()->set($this->key, self::CACHED);

        self::assertSame([0, "in\necho\0", ''], $this->runModule($echo, "in\n"));
        self::assertFileExists($this->precompiled(self::CACHED, $echo), 'precompiled for the kept version');

        (new Filesystem())->remove($this->workspace->path.'/wasmtime/precompiled');
        $this->workspace->values()->clear();
        $this->runModule($echo, '');
        $version = $this->workspace->values()->get($this->key);
        self::assertIsString($version);
        self::assertMatchesRegularExpression('/^wasmtime \d+\.\d+\.\d+/', $version);
    }

    /**
     * Runs a module in WasmtimeEngine: its status, stdout and stderr.
     *
     * @param resource|string $stdin
     *
     * @return array{int, string, string}
     */
    private function runModule(string $wasm, mixed $stdin): array
    {
        $stdout = fopen('php://memory', 'w+') ?: throw new \RuntimeException('no memory stream');
        $stderr = fopen('php://memory', 'w+') ?: throw new \RuntimeException('no memory stream');
        $status = (new WasmtimeEngine(new Wasmtime(TestWasmtime::get()->path, $this->workspace)))->run($wasm, new Command(['echo'], stdin: $stdin, stdout: $stdout, stderr: $stderr));
        rewind($stdout);
        rewind($stderr);

        return [$status, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    /** Where a module is precompiled for a version. */
    private function precompiled(string $version, string $wasm): string
    {
        $build = TestWasmtime::get()->path."\0".$version;

        return sprintf('%s/wasmtime/precompiled/%s/%s.cwasm', $this->workspace->path, substr(hash('xxh128', $build), 0, 16), hash('xxh128', $wasm));
    }
}
