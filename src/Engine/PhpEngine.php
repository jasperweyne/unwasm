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
use UnWasm\Compiler\Build\CompilerBuild;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Compiler\Compiler;
use UnWasm\Engine\Php\PhpModuleInstance;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Exception\WasmException;
use UnWasm\Runtime\Linker;
use UnWasm\Wasi\Wasi;
use UnWasm\Wasi\WasiThreads;
use UnWasm\Workspace;

/**
 * Runs modules compiled to PHP classes (see {@see Compiler}). run() and
 * instantiate() give a module the runtime's WASI, and wasi-threads when it
 * imports `thread-spawn` (see {@see WasiThreads}); link() instantiates it with
 * the imports of a Linker, PHP functions included.
 *
 * TODO: find out why OPcache's JIT gains nothing on the self-hosted compiler,
 * and why with opcache.jit=tracing its int64 build without precision flags
 * fails the bootstrap test (strlen() given an int, on the bounds check of a $m0
 * reference after a hot loop): that points to a JIT bug around references, to
 * reduce and report, after which CI can run a suite with the JIT.
 */
final class PhpEngine implements Engine
{
    /** Compiles the modules to the classes this engine runs. */
    public readonly Compiler $compiler;

    /**
     * @param ?CompilerBuild  $build     defaults to the fastest available (see
     *                                   {@see Compiler::__construct()})
     * @param ?CompileOptions $options   default: the defaults of CompileOptions
     * @param Workspace       $workspace keeps the compiled modules
     */
    public function __construct(
        ?CompilerBuild $build = null,
        ?CompileOptions $options = null,
        LoggerInterface $logger = new NullLogger(),
        Workspace $workspace = new Workspace(),
    ) {
        $this->compiler = new Compiler($build, $options, $logger, $workspace);
    }

    public function run(string $wasm, Command $command = new Command()): int
    {
        $class = $this->compiler->load($wasm);
        $wasi = new Wasi($command->args, $command->env, $command->preopens, $command->stdinStream(), $command->stdout, $command->stderr);
        $linker = new Linker();
        $linker->register(Wasi::MODULE, $wasi);
        $error = null;
        try {
            WasiThreads::provide($linker, $class);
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
     * @param ?array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                      $memories
     */
    public function instantiate(string $wasm, Command $command = new Command(), ?array $functions = null, array $memories = ['memory']): PhpModuleInstance
    {
        if (Module::isCommand($wasm)) {
            throw new \InvalidArgumentException('the module is a command (it exports _start): run it with run(), as it takes no calls');
        }
        $linker = new Linker();
        $linker->register(Wasi::MODULE, new Wasi($command->args, $command->env, $command->preopens, $command->stdinStream(), $command->stdout, $command->stderr));
        $class = $this->compiler->load($wasm);
        WasiThreads::provide($linker, $class);
        $instance = $linker->instantiate($class);
        // a reactor's initialisation, as Wasmtime and Node.js run it
        if (null !== $instance->export('_initialize')) {
            $instance->invoke('_initialize');
        }

        return new PhpModuleInstance($instance);
    }

    public function link(string $wasm, Linker $linker = new Linker()): CompiledModule
    {
        return $linker->instantiate($this->compiler->load($wasm));
    }
}
