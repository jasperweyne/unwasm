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

use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Engine\Wasmtime\WasmtimeModuleInstance;

/**
 * Runs command modules in a Wasmtime process, precompiled once (see
 * {@see Wasmtime}). A module that spawns threads (wasi-threads) is a
 * CompileException: Wasmtime runs none since version 47.
 */
final class WasmtimeEngine implements Engine
{
    public function __construct(
        public readonly Wasmtime $wasmtime,
    ) {
    }

    public function run(string $wasm, Command $command = new Command()): int
    {
        Module::refuseThreads($wasm, 'Wasmtime');
        [$options, $args] = Wasmtime::wasi($command);

        return $command->run($this->wasmtime->run($wasm, $options, $args));
    }

    /**
     * @param ?array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                      $memories
     */
    public function instantiate(string $wasm, Command $command = new Command(), ?array $functions = null, array $memories = ['memory']): WasmtimeModuleInstance
    {
        if (Module::isCommand($wasm)) {
            throw new \InvalidArgumentException('the module is a command (it exports _start): run it with run(), as it takes no calls');
        }

        Module::refuseThreads($wasm, 'Wasmtime');

        return new WasmtimeModuleInstance($this->wasmtime, $wasm, $functions ?? Module::functions($wasm), $memories, $command);
    }
}
