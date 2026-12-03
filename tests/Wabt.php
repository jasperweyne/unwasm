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

namespace UnWasm\Tests;

use PHPUnit\Framework\Assert;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use UnWasm\Engine\Command;
use UnWasm\Engine\Engine;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\NodeEngine;
use UnWasm\Engine\PipeModules;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Engine\WasmtimeEngine;

/**
 * wabt's wat2wasm, for the build and the tests: its WASI build (a pinned
 * release, downloaded from GitHub into var/wabt/ and checked against the
 * SHA-256 digest GitHub publishes), run on one of UnWasm's own engines. It
 * builds the driver of PipeModules (`composer build:driver`) and converts the
 * text fixtures for Node.js, which runs the binary format only.
 */
final class Wabt
{
    public const VERSION = '1.0.42';

    private const DIRECTORY = __DIR__.'/../var/wabt';

    private static ?self $tests = null;

    private ?string $module = null;

    public function __construct(private readonly Engine $engine)
    {
    }

    /**
     * Converts a module from the text format to the binary format.
     *
     * @param list<string> $options wat2wasm's (`--no-check`, ...)
     *
     * @throws \RuntimeException when wat2wasm rejects it, or cannot be
     *                           downloaded
     */
    public function wat2wasm(string $wat, array $options = []): string
    {
        $filesystem = new Filesystem();
        $work = $filesystem->tempnam(sys_get_temp_dir(), 'unwasm-wabt-');
        $filesystem->remove($work);
        $filesystem->mkdir($work);
        try {
            $filesystem->dumpFile("$work/in.wat", $wat);
            $stderr = fopen('php://memory', 'w+') ?: throw new \RuntimeException('cannot open a memory stream');
            $command = new Command(['wat2wasm', '/work/in.wat', '-o', '/work/out.wasm', ...$options], preopens: ['/work' => $work], stdout: $stderr, stderr: $stderr);
            if (0 !== $this->engine->run($this->module(), $command)) {
                rewind($stderr);

                throw new \RuntimeException('wat2wasm: '.trim((string) stream_get_contents($stderr)));
            }

            return (string) file_get_contents("$work/out.wasm");
        } finally {
            $filesystem->remove($work);
        }
    }

    /**
     * Builds the driver of PipeModules from its source.
     *
     * @throws \RuntimeException when wat2wasm cannot be downloaded or fails
     */
    public function buildDriver(): string
    {
        $wasm = $this->wat2wasm((string) file_get_contents(PipeModules::driverSource()));
        (new Filesystem())->dumpFile(PipeModules::driverPath(), $wasm);

        return PipeModules::driverPath();
    }

    /**
     * `composer build:driver`: builds the driver in Wasmtime (installed in var/,
     * as for the tests), else Node.js.
     */
    public static function buildDriverCommand(): void
    {
        $http = new Psr18Client(HttpClient::create(['headers' => ['User-Agent' => 'unwasm']]));
        try {
            $engine = new WasmtimeEngine(Wasmtime::install($http, $http, TestWorkspace::get()));
        } catch (\RuntimeException $e) {
            $node = Node::find(TestWorkspace::get()) ?? throw new \RuntimeException("no engine to run wat2wasm: {$e->getMessage()}, and no Node.js", 0, $e);
            $engine = new NodeEngine($node);
        }
        echo (new self($engine))->buildDriver(), "\n";
    }

    /**
     * The one of the tests: in a Wasmtime or Node.js that is there, else in the
     * Wasmtime of the tests (installed on first use); skips the test when there
     * is none, or wat2wasm cannot be downloaded.
     */
    public static function tests(): self
    {
        if (null === self::$tests) {
            $wasmtime = Wasmtime::find(TestWorkspace::get());
            $node = null === $wasmtime ? Node::find(TestWorkspace::get()) : null;
            $engine = match (true) {
                null !== $wasmtime => new WasmtimeEngine($wasmtime),
                null !== $node => new NodeEngine($node),
                default => new WasmtimeEngine(TestWasmtime::get()),
            };
            self::$tests = new self($engine);
        }

        return self::$tests;
    }

    /**
     * Builds the driver of PipeModules for the tests when it is missing or
     * older than its source.
     */
    public static function testDriver(): void
    {
        if (is_file(PipeModules::driverPath()) && filemtime(PipeModules::driverPath()) >= filemtime(PipeModules::driverSource())) {
            return;
        }
        try {
            self::tests()->buildDriver();
        } catch (\RuntimeException $e) {
            Assert::markTestSkipped("the driver of PipeModules cannot be built: {$e->getMessage()}");
        }
    }

    /**
     * A module in the binary format, converted from the text format (binary
     * passes through, invalid modules too: `--no-check`) for the tests of
     * engines that run the binary format only; cached in var/tests.
     */
    public static function binary(string $source): string
    {
        if (str_starts_with($source, "\0asm")) {
            return $source;
        }
        $file = sprintf('%s/var/tests/wat2wasm/%s.wasm', dirname(__DIR__), hash('xxh128', $source));
        if (is_file($file)) {
            return (string) file_get_contents($file);
        }
        try {
            $wasm = self::tests()->wat2wasm($source, ['--no-check']);
        } catch (\RuntimeException $e) {
            Assert::markTestSkipped($e->getMessage());
        }
        (new Filesystem())->dumpFile($file, $wasm);

        return $wasm;
    }

    /**
     * wat2wasm's module, downloaded on first use.
     *
     * @throws \RuntimeException when it cannot be downloaded or verified
     */
    private function module(): string
    {
        if (null !== $this->module) {
            return $this->module;
        }
        $file = sprintf('%s/wabt-%s-wat2wasm.wasm', self::DIRECTORY, self::VERSION);
        if (!is_file($file)) {
            $this->download($file);
        }

        return $this->module = (string) file_get_contents($file);
    }

    private function download(string $file): void
    {
        $http = HttpClient::create(['headers' => ['User-Agent' => 'unwasm']]);
        $name = sprintf('wabt-%s-wasi.tar.gz', self::VERSION);
        try {
            /** @var array{assets?: list<array{name: string, browser_download_url: string, digest?: ?string}>} $release */
            $release = $http->request('GET', 'https://api.github.com/repos/WebAssembly/wabt/releases/tags/'.self::VERSION)->toArray();
            $asset = array_values(array_filter($release['assets'] ?? [], static fn (array $a): bool => $a['name'] === $name))[0]
                ?? throw new \RuntimeException('wabt '.self::VERSION." has no $name");
            $bytes = $http->request('GET', $asset['browser_download_url'])->getContent();
        } catch (\Symfony\Contracts\HttpClient\Exception\ExceptionInterface $e) {
            throw new \RuntimeException("cannot download wabt: {$e->getMessage()}", 0, $e);
        }
        $digest = $asset['digest'] ?? '';
        if (!str_starts_with($digest, 'sha256:') || !hash_equals(substr($digest, 7), hash('sha256', $bytes))) {
            throw new \RuntimeException("$name does not match the SHA-256 digest GitHub publishes");
        }

        $filesystem = new Filesystem();
        $work = self::DIRECTORY.'/.download-'.bin2hex(random_bytes(6));
        $filesystem->mkdir($work);
        try {
            $filesystem->dumpFile("$work/$name", $bytes);
            $member = sprintf('wabt-%s/bin/wat2wasm', self::VERSION);
            (new \PharData("$work/$name"))->extractTo($work, $member);
            $filesystem->rename("$work/$member", $file, true);
        } finally {
            $filesystem->remove($work);
        }
    }
}
