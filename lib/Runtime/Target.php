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

namespace UnWasm\Runtime;

/**
 * The PHP integer model that generated code is emitted for.
 *
 * Every generated module records its target; the runtime refuses to load code
 * whose target the host cannot run.
 */
enum Target: string
{
    /** Native 64-bit integers. Requires 64-bit PHP. */
    case Int64 = 'int64';

    /** Portable: correct on both 32-bit and 64-bit PHP, at some speed cost. */
    case Int32 = 'int32';

    /** The minimum PHP_INT_SIZE (in bytes) this target needs. */
    public function requiredIntSize(): int
    {
        return match ($this) {
            self::Int64 => 8,
            self::Int32 => 4,
        };
    }
}
