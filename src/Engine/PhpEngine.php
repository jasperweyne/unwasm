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

namespace UnWasm\Engine;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Compiler\Compiler;
use UnWasm\Compiler\PhpAppCompiler;
use UnWasm\Compiler\PhpLibCompiler;
use UnWasm\Engine\Php\PhpModuleInstance;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Exception\WasmException;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Platform;
use UnWasm\Wasi\Wasi;
use UnWasm\Workspace;

/**
 * Runs modules compiled to PHP. A module is loaded as a PHP class, from the
 * workspace when it was compiled before, else compiled now (JIT) and kept there.
 * run() and instantiate() give it the runtime's WASI; link() instantiates it
 * with the imports of a Linker, PHP functions included.
 *
 * TODO: partial JIT: compile groups of functions into classes of their own on
 * first call, so a large module loads only what runs.
 * TODO: find out why OPcache's JIT gains nothing on the self-hosted compiler,
 * and why with opcache.jit=tracing its int64 build without precision flags
 * fails the bootstrap test (strlen() given an int, on the bounds check of a $m0
 * reference after a hot loop): that points to a JIT bug around references, to
 * reduce and report, after which CI can run a suite with the JIT.
 */
final class PhpEngine implements Engine
{
    public readonly CompileOptions $options;

    /**
     * @param ?Compiler       $compiler  defaults to the compiler compiled to
     *                                   PHP: a module runs in PHP when nothing
     *                                   faster can run it, so nothing faster
     *                                   can compile it either. The library
     *                                   build goes first, as it saves
     *                                   instantiating the compiler for every
     *                                   module. Compiling ahead of time
     *                                   (`unwasm compile`) takes the fastest
     *                                   compiler; what it keeps is loaded here
     *                                   all the same (see {@see Compiler::id()})
     * @param ?CompileOptions $options   default: the defaults of CompileOptions
     * @param Workspace       $workspace keeps the compiled modules, and the
     *                                   default compiler's source id
     */
    public function __construct(
        private ?Compiler $compiler = null,
        ?CompileOptions $options = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly Workspace $workspace = new Workspace(),
    ) {
        $this->options = $options ?? new CompileOptions();
    }

    public function run(string $wasm, Command $command = new Command()): int
    {
        $class = $this->load($wasm);
        $wasi = new Wasi($command->args, $command->env, $command->preopens, $command->stdinStream(), $command->stdout, $command->stderr);
        $linker = new Linker();
        $linker->register(Wasi::MODULE, $wasi);
        $error = null;
        try {
            $status = $wasi->start($linker->instantiate($class));
            if ($status < 0 || $status > 125) {
                [$status, $error] = [1, sprintf('invalid exit status %u: WASI exit statuses are 0-125', $status)];
            }
        } catch (LinkException $e) {
            [$status, $error] = [1, "cannot instantiate the module: {$e->getMessage()}"];
        } catch (Trap $e) {
            [$status, $error] = [self::ABORT_STATUS, "wasm trap: {$e->getMessage()}"];
        } catch (WasmException) {
            [$status, $error] = [self::ABORT_STATUS, 'wasm trap: uncaught exception'];
        }
        if (null !== $error && null !== $command->stderr) {
            fwrite($command->stderr, "unwasm: $error\n");
        }

        return $status;
    }

    /**
     * @param array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                     $memories
     */
    public function instantiate(string $wasm, Command $command = new Command(), array $functions = [], array $memories = ['memory']): PhpModuleInstance
    {
        if (Module::isCommand($wasm)) {
            throw new \InvalidArgumentException('the module is a command (it exports _start): run it with run(), as it takes no calls');
        }
        $linker = new Linker();
        $linker->register(Wasi::MODULE, new Wasi($command->args, $command->env, $command->preopens, $command->stdinStream(), $command->stdout, $command->stderr));
        $instance = $this->link($wasm, $linker);
        // a reactor's initialisation, as Wasmtime and Node.js run it
        if (null !== $instance->export('_initialize')) {
            $instance->invoke('_initialize');
        }

        return new PhpModuleInstance($instance);
    }

    public function link(string $wasm, Linker $linker = new Linker()): CompiledModule
    {
        return $linker->instantiate($this->load($wasm));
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
        $compiler = $this->compiler();
        $key = hash('xxh128', $compiler->id()."\0".implode("\0", $this->options->toArgs())."\0".$wasm);
        /** @var class-string<CompiledModule> $class */
        $class = 'UnWasm\\Compiled\\M'.$key;
        if (class_exists($class, false)) {
            return $class;
        }
        if ($this->workspace->loadClass($class)) {
            // the key covers the compiler source, so a mismatch is the
            // compiler's
            CompiledModule::assertCodeVersion($class);

            return $class;
        }

        if (!Platform::host()->opcache) {
            $this->logger->notice('unwasm: OPcache is disabled for the {sapi} SAPI; compiled modules run 30-40% faster with it (for the CLI: opcache.enable_cli=1)', [
                'sapi' => PHP_SAPI,
            ]);
        }
        $start = microtime(true);
        $code = $this->compile($wasm, $class);
        $this->logger->info('unwasm: compiled {class} ({bytes} bytes of wasm) in {seconds}s', [
            'class' => $class,
            'bytes' => strlen($wasm),
            'seconds' => round(microtime(true) - $start, 3),
        ]);
        $this->workspace->storeClass($class, $code);
        if (!$this->workspace->loadClass($class)) {
            throw new \RuntimeException("the workspace did not keep $class");
        }
        CompiledModule::assertCodeVersion($class);

        return $class;
    }

    /**
     * The PHP code of a module (binary or text format) as $class, compiled with
     * this engine's compiler and options; load() keeps it.
     *
     * @throws \UnWasm\Compiler\CompileException when the module does not
     *                                           compile
     */
    public function compile(string $wasm, string $class): string
    {
        return $this->compiler()->run(['compile', '--class', $class, ...$this->options->toArgs()], $wasm);
    }

    private function compiler(): Compiler
    {
        return $this->compiler ??= PhpLibCompiler::bundled(workspace: $this->workspace) ?? PhpAppCompiler::bundled(workspace: $this->workspace)
            ?? throw new \RuntimeException('no compiler available: build the self-hosted compiler (composer build:selfhost)');
    }
}
