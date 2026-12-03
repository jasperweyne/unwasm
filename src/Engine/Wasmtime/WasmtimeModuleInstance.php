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

namespace UnWasm\Engine\Wasmtime;

use UnWasm\Engine\Command;
use UnWasm\Engine\PipeModuleInstance;
use UnWasm\Engine\PipeModules;

/**
 * An instance in a Wasmtime process, which preloads the module and the thunks
 * module next to the driver (`--preload`).
 *
 *     $lib = new WasmtimeModuleInstance(Wasmtime::find(), $wasm, ['add' => [['i32', 'i32'], ['i32']]]);
 *     [$sum] = $lib->call('add', 2, 3);
 */
final class WasmtimeModuleInstance extends PipeModuleInstance
{
    /**
     * @param array<string, array{list<string>, list<string>}> $functions see {@see PipeModuleInstance}
     * @param list<string>                                     $memories
     */
    public function __construct(
        private readonly Wasmtime $wasmtime,
        private readonly string $wasm,
        array $functions,
        array $memories = ['memory'],
        Command $command = new Command(),
    ) {
        parent::__construct($functions, $memories, $command);
    }

    protected function command(): array
    {
        [$options, $args] = Wasmtime::wasi($this->command);

        return $this->wasmtime->command(PipeModules::driver(), ['-W', 'multi-memory=y', ...$options], $args, ['lib' => $this->wasm, 'thunks' => $this->thunks]);
    }

    protected function runtime(): string
    {
        return 'Wasmtime';
    }
}
