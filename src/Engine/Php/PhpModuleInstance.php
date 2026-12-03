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

namespace UnWasm\Engine\Php;

use UnWasm\Engine\ModuleInstance;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;

/**
 * An instance compiled to PHP (PhpEngine::instantiate(), or any CompiledModule).
 */
final class PhpModuleInstance implements ModuleInstance
{
    public function __construct(
        private readonly CompiledModule $instance,
    ) {
    }

    public function call(string $function, int|float ...$args): array
    {
        $results = $this->instance->invoke($function, ...$args);

        /** @var list<int|float> */
        return match (true) {
            null === $results => [],
            is_array($results) => array_values($results),
            default => [$results],
        };
    }

    public function exitCode(): ?int
    {
        return null;
    }

    public function read(int $offset, int $length, string $memory = 'memory'): string
    {
        $memory = $this->memory($memory);
        if ($offset < 0 || $length < 0 || $offset + $length > strlen($memory->bytes)) {
            throw Trap::memoryOutOfBounds();
        }

        return substr($memory->bytes, $offset, $length);
    }

    public function write(int $offset, string $bytes, string $memory = 'memory'): void
    {
        $memory = $this->memory($memory);
        if ($offset < 0 || $offset + strlen($bytes) > strlen($memory->bytes)) {
            throw Trap::memoryOutOfBounds();
        }
        $memory->bytes = substr_replace($memory->bytes, $bytes, $offset, strlen($bytes));
    }

    private function memory(string $name): Memory
    {
        $memory = $this->instance->export($name);

        return $memory instanceof Memory ? $memory : throw new \InvalidArgumentException("no exported memory named '$name'");
    }
}
