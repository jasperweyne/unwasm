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

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\UnWasm;
use UnWasm\Workspace;

/**
 * The first available of a list of engines, in order of preference: engines of
 * your own, or by name:
 *
 * - node: NodeEngine, with a Node.js that is installed (Node::find()). It takes
 *   the binary format only, and no modules that spawn threads (wasi-threads):
 *   those go to the next engine;
 * - wasmtime: WasmtimeEngine, with a Wasmtime that is there (Wasmtime::find())
 *   or, given an HTTP client, installed now (Wasmtime::install(): the latest
 *   release). It takes no modules that spawn threads either;
 * - php: PhpEngine, with the compile options given; always available.
 *
 * It makes the engines it is named, with what they need, when they are first
 * looked for: each once, when the ones before it are not available. A failed
 * install is not retried for a day, so a host without internet access or
 * proc_open() does not try it on every request. The choice is logged (PSR-3,
 * info; a failed install as a warning).
 *
 *     $status = (new AutoEngine())->run($wasm, new Command(['app', '--help'], preopens: ['/' => $dir]));
 *     $engine = new AutoEngine([$myEngine, ...UnWasm::SANDBOXED]);
 *     $engine = new AutoEngine(['php'], new CompileOptions(Target::Int32));
 */
final class AutoEngine implements Engine
{
    public const NAMES = ['node', 'wasmtime', 'php'];

    /** Seconds before a failed download is tried again. */
    private const RETRY_AFTER = 86400;

    private const DOWNLOAD_FAILED = 'unwasm.wasmtime.download-failed';

    /**
     * @var array<int, Engine|string> by position in the list: the engine, or
     *                                why it is not available
     */
    private array $found = [];

    private ?Engine $picked = null;

    /**
     * @param list<Engine|string>      $engines   in order of preference:
     *                                            engines, or names (NAMES)
     * @param ?CompileOptions          $options   how modules compile to PHP
     *                                            (php); default: the host's
     *                                            best target
     * @param ?ClientInterface         $client    downloads Wasmtime when none
     *                                            is found (PSR-18); without it,
     *                                            nothing is downloaded
     * @param ?RequestFactoryInterface $requests  the requests of $client
     *                                            (PSR-17)
     * @param Workspace                $workspace for Node.js, Wasmtime and
     *                                            PhpEngine
     * @param LoggerInterface          $logger    for the choice, and what the
     *                                            engines log (PSR-3)
     *
     * @throws \InvalidArgumentException for no engines, an unknown name, or a
     *                                   client without a request factory (or
     *                                   the other way around)
     */
    public function __construct(
        private readonly array $engines = UnWasm::ENGINES,
        private readonly ?CompileOptions $options = null,
        private readonly ?ClientInterface $client = null,
        private readonly ?RequestFactoryInterface $requests = null,
        private readonly Workspace $workspace = new Workspace(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        if ([] === $engines) {
            throw new \InvalidArgumentException('no engines to choose from');
        }
        foreach ($engines as $engine) {
            if (is_string($engine) && !in_array($engine, self::NAMES, true)) {
                throw new \InvalidArgumentException(sprintf("unknown engine '%s': %s", $engine, implode(', ', self::NAMES)));
            }
        }
        if ((null === $client) !== (null === $requests)) {
            throw new \InvalidArgumentException('a client needs a request factory, and the other way around');
        }
    }

    public function run(string $wasm, Command $command = new Command()): int
    {
        return $this->engine($wasm)->run($wasm, $command);
    }

    /**
     * @param ?array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                      $memories
     */
    public function instantiate(string $wasm, Command $command = new Command(), ?array $functions = null, array $memories = ['memory']): ModuleInstance
    {
        return $this->engine($wasm)->instantiate($wasm, $command, $functions, $memories);
    }

    /**
     * The first engine available; given a module, the first that takes it.
     *
     * @throws \RuntimeException when there is none, with why for each
     */
    public function engine(?string $wasm = null): Engine
    {
        $missing = [];
        foreach ($this->engines as $i => $engine) {
            $found = $this->found[$i] ??= $this->find($engine);
            if (is_string($found)) {
                $missing[] = $found;
            } elseif (null !== $wasm && $found instanceof NodeEngine && !str_starts_with($wasm, "\0asm")) {
                $missing[] = 'node: it takes the binary format only';
            } elseif (null !== $wasm && ($found instanceof NodeEngine || $found instanceof WasmtimeEngine) && Module::spawnsThreads($wasm)) {
                $missing[] = ($found instanceof NodeEngine ? 'node' : 'wasmtime').': it runs no wasi-threads modules';
            } else {
                if ($found !== $this->picked) {
                    $this->logger->info('unwasm: running modules in {engine}{skipped}', [
                        'engine' => self::name($found),
                        'skipped' => [] === $missing ? '' : ' (not '.implode('; ', $missing).')',
                    ]);
                    $this->picked = $found;
                }

                return $found;
            }
        }

        throw new \RuntimeException('no engine available: '.implode('; ', $missing));
    }

    /** An engine as the log names it. */
    private static function name(Engine $engine): string
    {
        return match (true) {
            $engine instanceof NodeEngine => "Node.js ({$engine->node->path})",
            $engine instanceof WasmtimeEngine => "Wasmtime ({$engine->wasmtime->path})",
            $engine instanceof PhpEngine => 'PHP',
            default => $engine::class,
        };
    }

    /** An engine of the list, or why it is not available. */
    private function find(Engine|string $engine): Engine|string
    {
        if ($engine instanceof Engine) {
            return $engine;
        }
        if ('php' === $engine) {
            return new PhpEngine(options: $this->options, logger: $this->logger, workspace: $this->workspace);
        }
        if (null === $this->workspace->path) {
            return "$engine: the workspace has no directory";
        }
        if ('node' === $engine) {
            $node = Node::find($this->workspace);

            return null !== $node ? new NodeEngine($node) : sprintf('node: no Node.js %d or newer installed', Node::MINIMUM_VERSION);
        }
        $wasmtime = $this->wasmtime();

        return $wasmtime instanceof Wasmtime ? new WasmtimeEngine($wasmtime) : "wasmtime: $wasmtime";
    }

    /** Wasmtime, found or installed; else why not. */
    private function wasmtime(): Wasmtime|string
    {
        $found = Wasmtime::find($this->workspace, logger: $this->logger);
        if (null !== $found) {
            return $found;
        }
        if (null === $this->client || null === $this->requests) {
            return 'none installed, and no HTTP client to download one';
        }
        if ($this->workspace->values()->has(self::DOWNLOAD_FAILED)) {
            return 'its download failed less than a day ago';
        }
        try {
            return Wasmtime::install($this->client, $this->requests, $this->workspace, logger: $this->logger);
        } catch (\RuntimeException $e) {
            $this->workspace->values()->set(self::DOWNLOAD_FAILED, true, self::RETRY_AFTER);
            $this->logger->warning('unwasm: cannot install Wasmtime, not trying again for a day: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return "cannot install it: {$e->getMessage()}";
        }
    }
}
