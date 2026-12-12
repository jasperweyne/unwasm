<?php

/*
 * Copyright 2021-2026 Jasper Weyne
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

namespace UnWasm;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Engine\AutoEngine;
use UnWasm\Engine\Command;
use UnWasm\Engine\Engine;
use UnWasm\Engine\ExitedModuleInstance;
use UnWasm\Engine\Module;
use UnWasm\Engine\ModuleInstance;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\Wasmtime\Wasmtime;

/**
 * Runs and instantiates modules in the fastest engine available, a thin wrapper
 * around Engine\AutoEngine. The engines:
 *
 * - node: in V8, in a Node.js process; the binary format only. Its WASI is no
 *   sandbox for modules that are not trusted (as its documentation says): leave
 *   it out for those (SANDBOXED);
 * - wasmtime: natively, in a Wasmtime process, which sees only what it is given;
 *   downloaded when none is installed, given an HTTP client. Neither it nor node
 *   runs modules that spawn threads (wasi-threads);
 * - php: compiled to PHP by the unwasm compiler (compiler/), with the WASI of
 *   the runtime; runs wherever PHP does (shared hosting included), by orders of
 *   magnitude slower. It confines the module as Wasmtime does, but inside the
 *   PHP process: a fatal PHP error (memory exhausted) ends both.
 *
 * Node.js and Wasmtime keep what they make in the directory of the Workspace,
 * so without one only PHP runs modules.
 *
 * A command module (one that exports `_start`) runs to its end, as a program
 * does (see {@see Engine} for what a run gives), and comes back as an
 * ExitedModuleInstance: its exit status, and no calls. Any other module is
 * instantiated for PHP to call into. An instance in a process calls only the
 * functions (by default, every exported function of numbers) and accesses only
 * the memories declared to it, and gets no standard streams, which carry PHP's
 * requests (see Engine\PipeModuleInstance); for an instance with streams, take
 * the `php` engine. Engines import nothing but WASI into a module: a module
 * that imports PHP functions goes through Engine\PhpEngine::link().
 *
 *     $status = (new UnWasm())->runFile('app.wasm', args: ['--verbose'], preopens: ['/data' => $dir])->exitCode();
 *
 *     $lib = (new UnWasm())->runFile('lib.wasm');
 *     [$sum] = $lib->call('add', 2, 3);
 *
 *     $http = new \Symfony\Component\HttpClient\Psr18Client(); // client and request factory
 *     $app = (new UnWasm(client: $http, requests: $http))->runFile('app.wasm');
 *     $app = (new UnWasm(UnWasm::SANDBOXED))->runFile('untrusted.wasm');
 *     $app = (new UnWasm([$myEngine, ...UnWasm::ENGINES]))->runFile('app.wasm');
 */
final class UnWasm
{
    /** In order of preference. */
    public const ENGINES = ['node', 'wasmtime', 'php'];

    public const SANDBOXED = ['wasmtime', 'php'];

    /** an engine, or the AutoEngine that picks it */
    private Engine $engine;

    /** whether the AutoEngine is to give the one engine it was named */
    private bool $named;

    /**
     * @param Engine|string|list<Engine|string> $engine    an engine, one by name
     *                                                     (node, wasmtime, php; auto: ENGINES), or a list of them in order
     *                                                     of preference, of which modules run in the first available
     *                                                     (AutoEngine)
     * @param ?CompileOptions                   $options   how modules compile to PHP (php; see
     *                                                     AutoEngine)
     * @param ?ClientInterface                  $client    downloads Wasmtime when none is
     *                                                     installed (PSR-18; wasmtime); without
     *                                                     it, nothing is downloaded
     * @param ?RequestFactoryInterface          $requests  the requests of $client (PSR-17)
     * @param Workspace                         $workspace what the engines keep between runs
     * @param LoggerInterface                   $logger    for what the engines log (PSR-3)
     *
     * @throws \InvalidArgumentException for an unknown engine name, no engines,
     *                                   or a client without a request factory
     *                                   (or the other way around)
     */
    public function __construct(
        Engine|string|array $engine = self::ENGINES,
        ?CompileOptions $options = null,
        ?ClientInterface $client = null,
        ?RequestFactoryInterface $requests = null,
        Workspace $workspace = new Workspace(),
        LoggerInterface $logger = new NullLogger(),
    ) {
        $this->named = is_string($engine) && 'auto' !== $engine;
        if (!$engine instanceof Engine) {
            $engine = new AutoEngine('auto' === $engine ? self::ENGINES : (array) $engine, $options, $client, $requests, $workspace, $logger);
        } elseif ((null === $client) !== (null === $requests)) {
            throw new \InvalidArgumentException('a client needs a request factory, and the other way around');
        }
        $this->engine = $engine;
    }

    /**
     * Runs a command module (binary or text format) to its end, or instantiates
     * any other module for PHP to call into.
     *
     * @param ?array<string, array{list<string>, list<string>}> $functions the
     *                                                                     functions PHP calls: name => [parameter types, result types], of
     *                                                                     i32, i64, f32 and f64 (what an instance in a process can call);
     *                                                                     null for every exported function of those types, which a
     *                                                                     module in the binary format gives
     * @param list<string>                                      $args      the command line, program name first
     * @param array<string, string>                             $env       environment variables (none are inherited)
     * @param array<string, string>                             $preopens  guest path => host directory
     * @param resource|string|null                              $stdin     what it reads, default: none
     * @param resource|null                                     $stdout    where it writes, default: none (discarded)
     * @param resource|null                                     $stderr    where it writes errors, default: none (discarded)
     * @param list<string>                                      $memories  the memories PHP reads and writes, by export name
     *                                                                     (what an instance in a process can access)
     *
     * @throws Compiler\CompileException when the module does not compile
     */
    public function run(string $wasm, ?array $functions = null, array $args = ['main.wasm'], array $env = [], array $preopens = [], mixed $stdin = null, mixed $stdout = null, mixed $stderr = null, array $memories = ['memory']): ModuleInstance
    {
        $command = new Command($args, $env, $preopens, $stdin, $stdout, $stderr);
        if (Module::isCommand($wasm)) {
            return new ExitedModuleInstance($this->engine()->run($wasm, $command));
        }

        return $this->engine()->instantiate($wasm, $command, $functions, $memories);
    }

    /**
     * Runs or instantiates a module file (see {@see self::run()}), with its
     * path as the program name.
     *
     * @param ?array<string, array{list<string>, list<string>}> $functions the
     *                                                                     functions PHP calls (see {@see self::run()})
     * @param list<string>                                      $args      the module's arguments
     * @param array<string, string>                             $env       environment variables (none are inherited)
     * @param array<string, string>                             $preopens  guest path => host directory
     * @param resource|string|null                              $stdin     what it reads, default: none
     * @param resource|null                                     $stdout    where it writes, default: none (discarded)
     * @param resource|null                                     $stderr    where it writes errors, default: none (discarded)
     * @param list<string>                                      $memories  the memories PHP reads and writes, by export name
     *
     * @throws \RuntimeException when the file cannot be read
     */
    public function runFile(string $path, ?array $functions = null, array $args = [], array $env = [], array $preopens = [], mixed $stdin = null, mixed $stdout = null, mixed $stderr = null, array $memories = ['memory']): ModuleInstance
    {
        $wasm = @file_get_contents($path);
        if (false === $wasm) {
            throw new \RuntimeException("cannot read $path");
        }

        return $this->run($wasm, $functions, [$path, ...$args], $env, $preopens, $stdin, $stdout, $stderr, $memories);
    }

    /**
     * The engine: the one given, the one named (looked for, or installed with
     * the client, on first use), or the AutoEngine of a list.
     *
     * @throws \RuntimeException when the engine named is not available
     */
    public function engine(): Engine
    {
        if ($this->named && $this->engine instanceof AutoEngine) {
            $this->engine = $this->engine->engine();
        }

        return $this->engine;
    }
}
