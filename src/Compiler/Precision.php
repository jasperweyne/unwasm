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

/**
 * What generated code may give up for speed (see compiler/src/options.rs for
 * when each is safe). The default is exact WebAssembly semantics; a different
 * setting is a different class.
 */
final class Precision
{
    /**
     * @param bool $fastI32      i32 add/sub results are not wrapped: correct
     *                           while they do not overflow
     * @param bool $fastI64      i64 add/sub/mul use PHP's native arithmetic
     *                           (int64 target): correct while they do not
     *                           overflow
     * @param bool $fastF32      f32 arithmetic in double precision, rounded
     *                           only when the bits are needed
     * @param bool $boundsChecks check memory accesses; off is unsafe (an out of
     *                           bounds access is undefined)
     */
    public function __construct(
        public readonly bool $fastI32 = false,
        public readonly bool $fastI64 = false,
        public readonly bool $fastF32 = false,
        public readonly bool $boundsChecks = true,
    ) {
    }

    /** All arithmetic fast; bounds checks stay on. */
    public static function fast(): self
    {
        return new self(true, true, true);
    }

    /** @return list<string> */
    public function toArgs(): array
    {
        $fast = array_keys(array_filter(['i32' => $this->fastI32, 'i64' => $this->fastI64, 'f32' => $this->fastF32]));
        $args = [] === $fast ? [] : ['--fast', implode(',', $fast)];

        return $this->boundsChecks ? $args : [...$args, '--no-bounds-checks'];
    }
}
