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

namespace UnWasm\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use UnWasm\Compiler\Compiler;
use UnWasm\Compiler\LibAbi;
use UnWasm\Compiler\WasmtimeAppCompiler;
use UnWasm\Compiler\WasmtimeLibCompiler;
use UnWasm\Tests\TestCompiler;
use UnWasm\Tests\TestWasmtime;

/**
 * The compiler's builds in Wasmtime produce what the native compiler produces.
 */
#[CoversClass(WasmtimeAppCompiler::class)]
#[CoversClass(WasmtimeLibCompiler::class)]
#[CoversClass(LibAbi::class)]
final class WasmtimeCompilerTest extends RuntimeCompilerTestCase
{
    protected static function compiler(string $build): Compiler
    {
        return 'lib' === $build
            ? new WasmtimeLibCompiler(TestWasmtime::get(), TestCompiler::libModule())
            : new WasmtimeAppCompiler(TestWasmtime::get(), TestCompiler::wasiModule());
    }
}
