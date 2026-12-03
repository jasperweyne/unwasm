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

/**
 * A command module that ran to its end (UnWasm::run()): its exit status (see
 * Engine for what a run gives). Its instance is gone, so it takes no calls and
 * has no memory to access.
 */
final class ExitedModuleInstance implements ModuleInstance
{
    public function __construct(
        private readonly int $exitCode,
    ) {
    }

    public function call(string $function, int|float ...$args): array
    {
        throw $this->refuse();
    }

    public function read(int $offset, int $length, string $memory = 'memory'): string
    {
        throw $this->refuse();
    }

    public function write(int $offset, string $bytes, string $memory = 'memory'): void
    {
        throw $this->refuse();
    }

    public function exitCode(): int
    {
        return $this->exitCode;
    }

    private function refuse(): \LogicException
    {
        return new \LogicException("the module is a command, which ran to its end (exit status {$this->exitCode}): it takes no calls");
    }
}
