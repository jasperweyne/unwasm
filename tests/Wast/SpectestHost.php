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

namespace UnWasm\Tests\Wast;

use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Extern\GlobalVar;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Extern\Table;
use UnWasm\Runtime\Instance;
use UnWasm\Runtime\Math\Target64\F32;

/**
 * The "spectest" host module the official testsuite imports from.
 */
final class SpectestHost implements Instance
{
    /** @var array<string, FuncRef|GlobalVar|Table|Memory> */
    private array $exports = [];

    public function __construct()
    {
        $noop = static fn (mixed ...$args) => null;
        foreach ([
            'print' => ':',
            'print_i32' => 'i:',
            'print_i64' => 'I:',
            'print_f32' => 'f:',
            'print_f64' => 'F:',
            'print_i32_f32' => 'if:',
            'print_f64_f64' => 'FF:',
        ] as $name => $type) {
            $this->exports[$name] = new FuncRef($type, $noop);
        }
        $this->exports += [
            'global_i32' => new GlobalVar('i', false, 666),
            'global_i64' => new GlobalVar('I', false, 666),
            'global_f32' => new GlobalVar('f', false, F32::round(666.6)),
            'global_f64' => new GlobalVar('F', false, 666.6),
            'table' => new Table('r', 10, 20),
            'table64' => new Table('r', 10, 20, null, true),
            'memory' => new Memory(1, 2),
        ];
    }

    public function export(string $name): FuncRef|Memory|Table|GlobalVar|null
    {
        return $this->exports[$name] ?? null;
    }
}
