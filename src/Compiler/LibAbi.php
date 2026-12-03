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

namespace UnWasm\Compiler;

use UnWasm\Engine\ModuleInstance;
use UnWasm\Runtime\Exception\Trap;

/**
 * Calls the library build through its exports (see compiler/src/abi.rs),
 * wherever the instance runs.
 *
 * @internal for PhpLibCompiler, NodeLibCompiler and WasmtimeLibCompiler
 */
final class LibAbi
{
    /** The exported functions: name => [parameter types, result types]. */
    public const FUNCTIONS = [
        'unwasm_alloc' => [['i32'], ['i32']],
        'unwasm_free' => [['i32', 'i32'], []],
        'unwasm_run' => [['i32', 'i32', 'i32', 'i32'], ['i32']],
        'unwasm_output_ptr' => [[], ['i32']],
        'unwasm_output_len' => [[], ['i32']],
    ];

    /**
     * @param list<string> $args
     *
     * @throws CompileException when the compiler rejects the input, or crashes
     *                          (with the Trap as the previous)
     */
    public static function run(ModuleInstance $compiler, array $args, string $input): string
    {
        $args = implode("\0", $args);
        try {
            $argPtr = self::put($compiler, $args);
            $inputPtr = self::put($compiler, $input);
            [$status] = $compiler->call('unwasm_run', $argPtr, strlen($args), $inputPtr, strlen($input));
            [$ptr] = $compiler->call('unwasm_output_ptr');
            [$len] = $compiler->call('unwasm_output_len');
            $output = $compiler->read((int) $ptr, (int) $len);
            $compiler->call('unwasm_free', $argPtr, strlen($args));
            $compiler->call('unwasm_free', $inputPtr, strlen($input));
        } catch (Trap $trap) {
            // a panic: the build aborts
            throw new CompileException('the compiler crashed: '.$trap->getMessage(), 0, $trap);
        }
        if (0 !== $status) {
            throw new CompileException($output);
        }

        return $output;
    }

    private static function put(ModuleInstance $compiler, string $bytes): int
    {
        $ptr = (int) $compiler->call('unwasm_alloc', strlen($bytes))[0];
        $compiler->write($ptr, $bytes);

        return $ptr;
    }
}
