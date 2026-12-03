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

namespace UnWasm\Runtime\Gc;

/**
 * A GC struct. Fields are indexed from 0; packed (i8/i16) fields hold their
 * unsigned value, and on the int32 target an i64 field holds a
 * Math\Target32\I64.
 */
final class GcStruct
{
    /** @param array<int, mixed> $fields */
    public function __construct(
        /**
         * The canonical key of the struct type (see
         * {@see \UnWasm\Runtime\Types}).
         */
        public readonly string $type,
        public array $fields,
    ) {
    }
}
