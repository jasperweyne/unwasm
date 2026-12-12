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

namespace UnWasm\Tests\Wasmtime;

use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Tests\Wast\Runner;
use UnWasm\Tests\Wast\WastTestCase;

/**
 * Wasmtime's own scripts (tests/misc_testsuite of the tests/wasmtime-testsuite
 * submodule): regression tests of its compilers, mostly for features of
 * WebAssembly 3.0. A script names the features and options it needs in
 * `;;! name = value` lines; scripts that need others (components, fuel, stack
 * switching, Wasmtime options) are left out, as are the directories of
 * components and fuel.
 *
 * The runner does as Wasmtime's: a named module is registered under its name,
 * and "wasmtime" "gc" (a collection) is a host function, which does nothing
 * here: PHP collects garbage itself.
 */
abstract class WasmtimeTestCase extends WastTestCase
{
    /** The features of the `;;!` lines that unwasm implements. */
    private const FEATURES = [
        'bulk_memory', 'exceptions', 'extended_const', 'function_references', 'gc',
        'memory64', 'multi_memory', 'reference_types', 'relaxed_simd', 'simd', 'tail_call', 'threads',
    ];

    /**
     * @var list<string> directories of scripts that are not core WebAssembly
     */
    private const SKIPPED_DIRS = ['component-model', 'component-model-threading', 'fuel'];

    /**
     * Scripts left out although their features are implemented.
     *
     * @var array<string, string> script => why
     */
    private const SKIPPED = [
        'gc/alias-region-exn-tag' => 'has components',
        'gc/alias-region-gc-field-inlining' => 'has components',
        'gc/alias-region-struct-subtype' => 'has components',
    ];

    /**
     * Where Wasmtime's messages, or its choices, are not the specification's.
     *
     * - call_indirect past the end of a table traps with "undefined element"
     *   (the specification's message), not "out of bounds";
     * - table.copy past the end traps with "out of bounds table access" (the
     *   specification's), not "undefined element";
     * - an array too large to allocate traps with "out of memory", not
     *   "allocation size too large";
     * - array.copy on null traps with "null array reference", not "null
     *   reference";
     * - a data segment out of bounds traps at instantiation, as the
     *   specification has it since 2.0, rather than failing to link;
     * - a wait on a memory that is not shared traps with "expected shared
     *   memory" (the threads proposal's message), not "atomic wait on
     *   non-shared memory".
     */
    protected const KNOWN_DEVIATIONS = [
        'function-references/call_indirect:42' => 'assert_trap',
        'function-references/call_indirect:45' => 'assert_trap',
        'function-references/call_indirect:48' => 'assert_trap',
        'function-references/call_indirect:51' => 'assert_trap',
        'function-references/call_indirect:54' => 'assert_trap',
        'function-references/call_indirect:57' => 'assert_trap',
        'table_copy:63' => 'assert_trap',
        'gc/array-alloc-too-large:18' => 'assert_trap',
        'gc/array-alloc-too-large:19' => 'assert_trap',
        'gc/big-array-overflow:18' => 'assert_trap',
        'gc/cow-order-trapping-elem-expr:12' => 'assert_trap_module',
        'gc/issue-13034:15' => 'assert_trap',
        'gc/array-copy-non-gc-refs:233' => 'assert_trap',
        'gc/array-copy-non-gc-refs:250' => 'assert_trap',
        'memory64/bounds:4' => 'assert_unlinkable',
        'threads/atomics_wait_address:75' => 'assert_trap',
        'threads/atomics_wait_address:76' => 'assert_trap',
    ];

    public static function scripts(): iterable
    {
        foreach (parent::scripts() as $name => [$file]) {
            if ('' !== $file && (in_array(explode('/', $name)[0], self::SKIPPED_DIRS, true) || isset(self::SKIPPED[$name]) || !self::implemented($file))) {
                continue;
            }
            yield $name => [$file];
        }
    }

    protected static function scriptDir(): string
    {
        return dirname(__DIR__).'/wasmtime-testsuite/tests/misc_testsuite';
    }

    protected static function runner(): Runner
    {
        $runner = new Runner(registerNamed: true);
        $runner->host('wasmtime', 'gc', FuncRef::host(':', static function (): void {}));

        return $runner;
    }

    /**
     * Whether unwasm implements every feature and option the script's `;;!`
     * lines name.
     */
    private static function implemented(string $file): bool
    {
        preg_match_all('/^;;!\s*(\w+)/m', (string) file_get_contents($file), $m);

        return [] === array_diff($m[1], self::FEATURES);
    }
}
