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
 * A pending tail call, returned by the body of a function that makes tail calls
 * to the trampoline that called it, which then makes the call.
 *
 * @internal
 */
final class TailCall
{
    /** @param list<mixed> $args */
    public function __construct(
        public readonly \Closure $fn,
        public readonly array $args,
    ) {
    }
}
