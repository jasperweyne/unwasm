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

use UnWasm\Runtime\Exception\Trap;
use UnWasm\Wasi\ProcExit;

/**
 * A module instance, for PHP to call its exported functions and work in its
 * memories (Engine::instantiate()): the same whether it runs in PHP
 * (Php\PhpModuleInstance) or in a process (PipeModuleInstance). Values are PHP
 * ints and floats; a memory is named by its export name ("memory" by default,
 * so a module with more than one can be read and written in each) and addressed
 * by byte offset.
 */
interface ModuleInstance
{
    /**
     * @return list<int|float> its results
     *
     * @throws Trap                      when the call traps
     * @throws ProcExit                  when the module calls `proc_exit`
     * @throws \InvalidArgumentException for an unknown function, or the wrong
     *                                   number of arguments
     */
    public function call(string $function, int|float ...$args): array;

    /**
     * @throws Trap                      when the range is out of bounds
     * @throws \InvalidArgumentException for a memory that is not exported (or
     *                                   declared)
     */
    public function read(int $offset, int $length, string $memory = 'memory'): string;

    /**
     * @throws Trap                      when the range is out of bounds
     * @throws \InvalidArgumentException for a memory that is not exported (or
     *                                   declared)
     */
    public function write(int $offset, string $bytes, string $memory = 'memory'): void;

    /**
     * The exit status of a command module that ran to its end; null for an
     * instance that takes calls.
     */
    public function exitCode(): ?int;
}
