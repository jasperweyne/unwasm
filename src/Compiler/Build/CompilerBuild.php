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

use UnWasm\Compiler\CompileException;
use UnWasm\Compiler\Compiler;
use UnWasm\Compiler\LibAbi;
use UnWasm\Compiler\Precision;

/**
 * A build of the unwasm compiler (compiler/), which Compiler runs: the native
 * binary, or one of its two wasm builds, which need no binary built for this
 * platform:
 *
 * - the library build (var/selfhost/compiler-lib.wasm), called through its
 *   exports (see {@see LibAbi}), one instance for every request;
 * - the WASI build (var/selfhost/compiler-wasi.wasm), run as a command, a run
 *   per request, with the native binary's command line and exit statuses.
 *
 * Each runs in Wasmtime or Node.js, at close to native speed, or compiled to
 * PHP by the native compiler (`composer build:selfhost`), by orders of
 * magnitude slower. The PHP builds use --no-bounds-checks and fast f32 (and
 * fast i32 on int64, not on int32, see {@see Precision}): the compiler is
 * trusted code, whose output the selfhost tests compare with the native
 * compiler's. All produce the same output for the same request.
 */
interface CompilerBuild
{
    /**
     * Runs a compiler command on the input bytes and returns its standard
     * output: for `compile`, the files of the module, each its path, a NUL, its
     * length in bytes, a NUL and its contents; for `wast`, the PHP.
     *
     * @param list<string> $args the command line without the input path and
     *                           output option, e.g. ['compile', '--class',
     *                           'Ns\\Mod']
     *
     * @throws CompileException
     */
    public function run(array $args, string $input): string;

    /**
     * The version of the compiler built (`unwasm version`): the id of its
     * source, which builds of the same source share, as they produce the same
     * output, so it keys what they compile (see {@see BuildVersion}).
     */
    public function version(): string;
}
