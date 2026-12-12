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

use UnWasm\Engine\Node\Node;
use UnWasm\Engine\Node\NodeModuleInstance;

/**
 * Runs command modules in a Node.js process, through the driver script next to
 * Node (driver.mjs), which ends the run as Engine says. A module in the text
 * format is a CompileException, as is one that spawns threads (wasi-threads),
 * which Node.js's WASI does not run.
 */
final class NodeEngine implements Engine
{
    public function __construct(
        public readonly Node $node,
    ) {
    }

    public function run(string $wasm, Command $command = new Command()): int
    {
        Module::refuseThreads($wasm, 'Node.js');
        $config = json_encode([
            'args' => $command->args,
            'env' => (object) $command->env,
            'preopens' => (object) $command->preopens,
            'abort' => self::ABORT_STATUS,
        ], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES);

        return $command->run($this->node->process(['run', $this->node->module($wasm), $config]));
    }

    /**
     * @param ?array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                      $memories
     */
    public function instantiate(string $wasm, Command $command = new Command(), ?array $functions = null, array $memories = ['memory']): NodeModuleInstance
    {
        if (Module::isCommand($wasm)) {
            throw new \InvalidArgumentException('the module is a command (it exports _start): run it with run(), as it takes no calls');
        }

        Module::refuseThreads($wasm, 'Node.js');

        return new NodeModuleInstance($this->node, $wasm, $functions ?? Module::functions($wasm), $memories, $command);
    }
}
