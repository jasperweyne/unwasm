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

namespace UnWasm\Console;

/**
 * Errors as the native binary reports them: `unwasm: message` on stderr,
 * status 1.
 */
final class Errors
{
    public static function report(string $message): int
    {
        fwrite(\STDERR, "unwasm: $message\n");

        return 1;
    }

    /**
     * Runs a command, reporting what it throws for bad input.
     *
     * @param \Closure(): int $command
     */
    public static function catch(\Closure $command): int
    {
        try {
            return $command();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            // CompileException, a missing directory, a failed Wasmtime install, ...
            return self::report($e->getMessage());
        }
    }
}
