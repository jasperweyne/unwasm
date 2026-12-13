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

namespace UnWasm\Compiler\Build;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Workspace;

/** The WASI build, run by Wasmtime. */
final class WasmtimeAppBuild implements CompilerBuild
{
    private ?string $bytes = null;

    public function __construct(
        private readonly Wasmtime $wasmtime,
        public readonly string $module,
    ) {
    }

    /** The WASI build in var/selfhost/. */
    public static function defaultModule(): string
    {
        return dirname(__DIR__, 3).'/var/selfhost/compiler-wasi.wasm';
    }

    /**
     * The WASI build run by a Wasmtime that is already there (see
     * Wasmtime::find()); null when either is missing.
     */
    public static function find(Workspace $workspace = new Workspace(), LoggerInterface $logger = new NullLogger()): ?self
    {
        $module = self::defaultModule();
        $wasmtime = is_file($module) ? Wasmtime::find($workspace, logger: $logger) : null;

        return null !== $wasmtime ? new self($wasmtime, $module) : null;
    }

    public function run(array $args, string $input): string
    {
        $process = $this->wasmtime->run($this->module(), [], NativeBuild::commandLine($args));
        $process->setInput($input);
        $status = $process->run();

        return NativeBuild::output($status, $process->getOutput(), $process->getErrorOutput());
    }

    public function version(): string
    {
        return BuildVersion::of($this, $this->module, $this->wasmtime->workspace);
    }

    private function module(): string
    {
        return $this->bytes ??= (string) file_get_contents($this->module);
    }
}
