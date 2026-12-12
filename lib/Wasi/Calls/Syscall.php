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

namespace UnWasm\Wasi\Calls;

/**
 * Marks a method as a WASI function: its import name and signature (see FuncRef).
 * `Wasi` exports every marked method; it passes i32 parameters as unsigned.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class Syscall
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        /**
         * Whether a trap in it is an out of bounds access of its own, EFAULT:
         * not for one that lets other threads run (sched_yield), whose traps
         * are theirs.
         */
        public readonly bool $faults = true,
    ) {
    }
}
