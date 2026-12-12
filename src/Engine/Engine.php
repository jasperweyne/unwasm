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

use UnWasm\Compiler\CompileException;

/**
 * Runs WASI preview1 command modules (see {@see \UnWasm\UnWasm} for the engines).
 *
 * A run is like running a program: it gets the command line, environment,
 * preopened directories and standard streams of a Command, and ends with an
 * exit status, the same in every engine, so a caller need not know which engine
 * ran:
 *
 * - `proc_exit(n)` ends it with n, returning from `_start` with 0;
 * - n outside 0-125 (which shells and Wasmtime reserve) with 1;
 * - a module that cannot be instantiated (unknown import, ...) with 1;
 * - a trap, or an uncaught wasm exception, with the platform's abort status
 *   (ABORT_STATUS),
 *
 * the last three with a message on stderr. Only what is wrong on the host's
 * side throws: a module that does not compile, an invalid Command.
 *
 * An engine also instantiates modules that are not commands for PHP to call
 * into (instantiate()), with the WASI of a Command; `proc_exit` then throws a
 * ProcExit in every engine. Command modules are refused, as Wasmtime gives a
 * preloaded command no memories.
 */
interface Engine
{
    /** What abort() gives on this platform. */
    public const ABORT_STATUS = \PHP_OS_FAMILY === 'Windows' ? 3 : 134;

    /**
     * Runs a command module (binary or text format) and returns its exit status.
     *
     * @throws CompileException when the module is malformed or invalid
     */
    public function run(string $wasm, Command $command = new Command()): int;

    /**
     * Instantiates a module (binary or text format) that is not a command for
     * PHP to call into, with WASI as the command gives it.
     *
     * @param ?array<string, array{list<string>, list<string>}> $functions the
     *                                                                     functions PHP calls: name => [parameter types, result types], of
     *                                                                     i32, i64, f32 and f64 (what an instance in a process can call);
     *                                                                     null for every exported function of those types, which a
     *                                                                     module in the binary format gives (see {@see Module::functions()})
     * @param list<string>                                      $memories  the memories PHP reads and writes, by
     *                                                                     export name (what an instance in a process can access)
     *
     * @throws CompileException                        when the module is
     *                                                 malformed or invalid
     * @throws \InvalidArgumentException               for a command module (see
     *                                                 {@see Module}), standard
     *                                                 streams an instance in a
     *                                                 process cannot have, or
     *                                                 invalid declarations
     * @throws \UnWasm\Runtime\Exception\LinkException when an instance in PHP
     *                                                 cannot be linked
     */
    public function instantiate(string $wasm, Command $command = new Command(), ?array $functions = null, array $memories = ['memory']): ModuleInstance;
}
