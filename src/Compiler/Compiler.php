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

namespace UnWasm\Compiler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnWasm\Compiler\Build\CompilerBuild;
use UnWasm\Compiler\Build\NativeBuild;
use UnWasm\Compiler\Build\NodeAppBuild;
use UnWasm\Compiler\Build\NodeLibBuild;
use UnWasm\Compiler\Build\PhpAppBuild;
use UnWasm\Compiler\Build\PhpLibBuild;
use UnWasm\Compiler\Build\WasmtimeAppBuild;
use UnWasm\Compiler\Build\WasmtimeLibBuild;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Platform;
use UnWasm\Workspace;

/**
 * Compiles modules to PHP classes, which PhpEngine runs: load() loads a
 * module's class from the workspace when it was compiled before, else compiles
 * it now (JIT) and keeps it there, with its functions in chunk classes of a
 * file each, which load when one of their functions is first called, so a large
 * module loads only what runs (in a workspace with a directory; without, every
 * chunk loads with the class). compile() gives the files of a class of your own.
 */
final class Compiler
{
    public readonly CompileOptions $options;

    /** The compiler version, once found (see {@see self::version()}). */
    private ?string $version = null;

    /**
     * @param ?CompilerBuild  $build     the build that compiles; defaults to
     *                                   the fastest available: the native
     *                                   binary, else in Node.js (the library
     *                                   build, else the WASI build), else in
     *                                   Wasmtime, else compiled to PHP (the
     *                                   same order). Builds of a source produce
     *                                   the same output, so they share the
     *                                   modules kept (see
     *                                   {@see CompilerBuild::version()})
     * @param ?CompileOptions $options   default: the defaults of CompileOptions
     * @param Workspace       $workspace keeps the compiled modules, and the
     *                                   versions of the builds
     */
    public function __construct(
        private ?CompilerBuild $build = null,
        ?CompileOptions $options = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly Workspace $workspace = new Workspace(),
    ) {
        $this->options = $options ?? new CompileOptions();
    }

    /**
     * Loads a module (binary or text format) and returns its class name.
     *
     * @return class-string<CompiledModule>
     *
     * @throws LinkException when the compiler emits a generated code version
     *                       this runtime does not run
     */
    public function load(string $wasm): string
    {
        $name = 'M'.hash('xxh128', $this->version()."\0".implode("\0", $this->options->toArgs())."\0".$wasm);
        /** @var class-string<CompiledModule> $class */
        $class = 'UnWasm\\Compiled\\'.$name;
        if (class_exists($class, false)) {
            return $class;
        }
        if ($this->workspace->loadClass($class)) {
            $this->logger->info('unwasm: loaded {class}, compiled before, from the workspace', ['class' => $class]);
            // the key covers the compiler source, so a mismatch is the compiler's
            CompiledModule::assertCodeVersion($class);

            return $class;
        }

        if (!Platform::host()->opcache) {
            $this->logger->notice('unwasm: OPcache is disabled for the {sapi} SAPI; compiled modules run several times faster with it (for the CLI: opcache.enable_cli=1, which bin/unwasm turns on itself)', [
                'sapi' => PHP_SAPI,
            ]);
        }
        $files = $this->compile($wasm, $class);
        $code = $files["$name.php"];
        unset($files["$name.php"]);
        $this->workspace->storeClass($class, $code, $files);
        if (!$this->workspace->loadClass($class)) {
            throw new \RuntimeException("the workspace did not keep $class");
        }
        CompiledModule::assertCodeVersion($class);

        return $class;
    }

    /**
     * The PHP files of a module (binary or text format) as $class, compiled
     * with the build and options: `{Class}.php` first, then its functions in
     * chunk classes of a file each, `{Class}Chunk{k}.php`, which the class
     * loads when one of their functions is first called.
     *
     * @return array<string, string> path => contents
     *
     * @throws CompileException when the module does not compile
     */
    public function compile(string $wasm, string $class): array
    {
        $build = $this->build();
        $this->logger->info('unwasm: compiling {class} ({bytes} bytes of wasm) with {build}', [
            'class' => $class,
            'bytes' => strlen($wasm),
            'build' => (new \ReflectionClass($build))->getShortName(),
        ]);
        $start = microtime(true);
        // the build gives each file as its path, a NUL, its length in bytes,
        // a NUL and its contents
        $output = $build->run(['compile', '--class', $class, ...$this->options->toArgs()], $wasm);
        $this->logger->info('unwasm: compiled {class} in {seconds}s', ['class' => $class, 'seconds' => round(microtime(true) - $start, 3)]);
        $files = [];
        for ($at = 0; $at < strlen($output);) {
            $pathEnd = (int) strpos($output, "\0", $at);
            $lengthEnd = (int) strpos($output, "\0", $pathEnd + 1);
            $length = (int) substr($output, $pathEnd + 1, $lengthEnd - $pathEnd - 1);
            $files[substr($output, $at, $pathEnd - $at)] = substr($output, $lengthEnd + 1, $length);
            $at = $lengthEnd + 1 + $length;
        }

        return $files;
    }

    /**
     * The compiler version (see {@see CompilerBuild::version()}), which keys
     * the modules: that of the build compiled to PHP, where there is one, as
     * finding it starts no process, unlike the faster ones, so a module
     * compiled before loads without them. A release bundles builds of one
     * source, so it is theirs too.
     */
    private function version(): string
    {
        return $this->version ??= ($this->build ?? PhpLibBuild::bundled(workspace: $this->workspace)
            ?? PhpAppBuild::bundled(workspace: $this->workspace) ?? $this->build())->version();
    }

    private function build(): CompilerBuild
    {
        return $this->build ??= NativeBuild::find($this->workspace)
            ?? NodeLibBuild::find($this->workspace) ?? NodeAppBuild::find($this->workspace)
            ?? WasmtimeLibBuild::find($this->workspace, $this->logger) ?? WasmtimeAppBuild::find($this->workspace, $this->logger)
            ?? PhpLibBuild::bundled(workspace: $this->workspace) ?? PhpAppBuild::bundled(workspace: $this->workspace)
            ?? throw new \RuntimeException('no compiler available: build the native compiler or the self-hosted one (composer build:selfhost)');
    }
}
