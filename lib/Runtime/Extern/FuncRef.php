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

namespace UnWasm\Runtime\Extern;

use UnWasm\Runtime\SplitAbi;

/**
 * A function reference: a callable plus its WebAssembly signature.
 *
 * Types are canonical type keys (see {@see \UnWasm\Runtime\Types}): for most
 * functions the signature "<params>:<results>", one character per value type:
 * i = i32, I = i64, f = f32, F = f64, v = v128, r = funcref, e = externref (and
 * letters for the other reference types). For example "iI:f" takes an i32 and
 * an i64 and returns an f32.
 *
 * A function with i64 parameters or results uses one of two calling conventions.
 * By default (host functions and the int64 target) an i64 is one PHP value in
 * host form: an int, or a Target32\I64 when it does not fit PHP's ints.
 * Functions compiled for the int32 target are "split": an i64 parameter is two
 * ints (low half, then high half), a single i64 result is returned as its low
 * half with the high half in Target32\I64::$regHi, and several results are an
 * array with every i64 flattened into its halves. abi() adapts a reference to
 * the convention the caller uses.
 */
final class FuncRef
{
    private ?\Closure $adapted = null;

    public function __construct(
        public readonly string $type,
        public readonly \Closure $fn,
        public readonly bool $split = false,
        /**
         * For a function that makes tail calls: its body, which returns a
         * TailCall instead of making one (see {@see \UnWasm\Runtime\TailCall}),
         * in the same calling convention as $fn. Callers making a tail call use
         * it, so the stack does not grow.
         */
        public readonly ?\Closure $tail = null,
    ) {
    }

    /** Wraps a host (PHP) callable so it can be imported by a module. */
    public static function host(string $type, callable $fn): self
    {
        return new self($type, \Closure::fromCallable($fn));
    }

    /** The callable, for callers using the split convention or not. */
    public function abi(bool $split): \Closure
    {
        if ($split === $this->split) {
            return $this->fn;
        }

        return $this->adapted ??= $split ? SplitAbi::toSplit($this) : SplitAbi::fromSplit($this);
    }
}
