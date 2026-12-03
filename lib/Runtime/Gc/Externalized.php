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
 * An i31 reference converted to an externref by `extern.convert_any`.
 *
 * Inside the any hierarchy an i31 is a plain PHP int, which on the extern side
 * would be indistinguishable from a host int; this wrapper keeps it apart, and
 * `any.convert_extern` unwraps it. Structs and arrays need no wrapper: they are
 * objects of their own classes on both sides.
 */
final class Externalized
{
    public function __construct(public readonly int $value)
    {
    }
}
