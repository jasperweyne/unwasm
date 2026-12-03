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

namespace UnWasm\Tests\Integration\Engine;

use PHPUnit\Framework\Attributes\CoversClass;
use UnWasm\Engine\Wasmtime\WasmtimeModuleInstance;
use UnWasm\Tests\TestWasmtime;

#[CoversClass(WasmtimeModuleInstance::class)]
final class WasmtimeModuleInstanceTest extends PipeModuleInstanceTestCase
{
    protected function instanceOf(string $wat, array $functions, array $memories = ['memory']): WasmtimeModuleInstance
    {
        return new WasmtimeModuleInstance(TestWasmtime::get(), $wat, $functions, $memories);
    }
}
