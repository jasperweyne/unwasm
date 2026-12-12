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

namespace UnWasm\Tests\Unit;

use UnWasm\Engine\Command;
use UnWasm\Engine\Engine;
use UnWasm\Engine\ModuleInstance;

/**
 * An engine that records what it is asked to do: runs exit with 3, instances
 * take no calls.
 */
final class RecordingEngine implements Engine
{
    /** "run" or "instantiate" */
    public ?string $called = null;
    public ?string $wasm = null;
    public ?Command $command = null;
    /** @var ?array<string, array{list<string>, list<string>}> */
    public ?array $functions = null;

    public function run(string $wasm, Command $command = new Command()): int
    {
        [$this->called, $this->wasm, $this->command] = ['run', $wasm, $command];

        return 3;
    }

    public function instantiate(string $wasm, Command $command = new Command(), ?array $functions = null, array $memories = ['memory']): ModuleInstance
    {
        [$this->called, $this->wasm, $this->command, $this->functions] = ['instantiate', $wasm, $command, $functions];

        return new class implements ModuleInstance {
            public function call(string $function, int|float ...$args): array
            {
                return [];
            }

            public function read(int $offset, int $length, string $memory = 'memory'): string
            {
                return '';
            }

            public function write(int $offset, string $bytes, string $memory = 'memory'): void
            {
            }

            public function exitCode(): ?int
            {
                return null;
            }
        };
    }
}
