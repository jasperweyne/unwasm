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

namespace UnWasm\Tests\Wasmer;

use UnWasm\Tests\Wast\WastTestCase;

/**
 * Wasmer's own scripts (tests/wast/wasmer of the tests/wasmer-testsuite
 * submodule): regression tests of its compilers. Scripts that test what Wasmer
 * chooses and WebAssembly leaves open, or features unwasm does not implement,
 * are left out.
 */
abstract class WasmerTestCase extends WastTestCase
{
    /**
     * Scripts left out.
     *
     * @var array<string, string> script => why
     */
    private const SKIPPED = [
        'atomic-narrow-rmw' => 'threads (atomics)',
        'atomic-rmw-add-alias-spill' => 'threads (atomics)',
        'atomic32' => 'threads (atomics)',
        'atomic_load' => 'threads (atomics)',
        'atomic_offset_bug' => 'threads (atomics)',
        'riscv-issues' => 'threads (atomics)',
        'f32-abs-neg-nan-canonicalization' => "Wasmer's NaN canonicalization: WebAssembly lets NaN payloads through",
        'float-conversion-nan-canonicalization' => "Wasmer's NaN canonicalization: WebAssembly lets NaN payloads through",
        'loop-entry-nan-canonicalization' => "Wasmer's NaN canonicalization: WebAssembly lets NaN payloads through",
        'loop-nan-canonicalization' => "Wasmer's NaN canonicalization: WebAssembly lets NaN payloads through",
        'nan-canonicalization' => "Wasmer's NaN canonicalization: WebAssembly lets NaN payloads through",
        'return-nan-canonicalization' => "Wasmer's NaN canonicalization: WebAssembly lets NaN payloads through",
        'max_size_of_memory' => 'a memory of 65536 pages (4 GiB): more than memory_limit allows',
        'table_grow_max_elements' => "Wasmer's limit on table sizes",
        'table_huge' => "Wasmer's limit on table sizes",
    ];

    public static function scripts(): iterable
    {
        foreach (parent::scripts() as $name => $script) {
            if (!isset(self::SKIPPED[$name])) {
                yield $name => $script;
            }
        }
    }

    protected static function scriptDir(): string
    {
        return dirname(__DIR__).'/wasmer-testsuite/tests/wast/wasmer';
    }
}
