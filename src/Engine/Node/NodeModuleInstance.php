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

namespace UnWasm\Engine\Node;

use UnWasm\Engine\Command;
use UnWasm\Engine\PipeModuleInstance;
use UnWasm\Engine\PipeModules;

/**
 * An instance in a Node.js process, for a module in the binary format: the
 * driver script (driver.mjs) links the three modules, as Wasmtime's `--preload`
 * does. The module's standard input is empty, and its standard output goes to
 * the process's standard error.
 *
 *     $lib = new NodeModuleInstance(Node::find(), $wasm, ['add' => [['i32', 'i32'], ['i32']]]);
 *     [$sum] = $lib->call('add', 2, 3);
 */
final class NodeModuleInstance extends PipeModuleInstance
{
    /**
     * @param array<string, array{list<string>, list<string>}> $functions see {@see PipeModuleInstance}
     * @param list<string>                                     $memories
     */
    public function __construct(
        private readonly Node $node,
        private readonly string $wasm,
        array $functions,
        array $memories = ['memory'],
        Command $command = new Command(),
    ) {
        parent::__construct($functions, $memories, $command);
    }

    protected function command(): array
    {
        return $this->node->command([
            'instance',
            $this->node->module($this->wasm),
            $this->node->module($this->thunks),
            $this->node->module(PipeModules::driver()),
            json_encode([
                'args' => $this->command->args,
                'env' => (object) $this->command->env,
                'preopens' => (object) $this->command->preopens,
            ], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES),
        ]);
    }

    protected function runtime(): string
    {
        return 'Node.js';
    }
}
