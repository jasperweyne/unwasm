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

use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;

/**
 * Code generation options, passed to the compiler as command-line arguments.
 */
final class CompileOptions
{
    public readonly Target $target;

    /**
     * @param ?Target   $target        default: the best one for this host
     * @param int       $dispatchDepth block chains nested deeper than this
     *                                 become dispatch regions (0: every one)
     * @param bool      $indent        indent the generated code PER-CS style
     *                                 (off by default: deep nesting would make
     *                                 it mostly indentation)
     * @param Precision $precision     exact by default
     *
     * @throws \InvalidArgumentException for a negative dispatch depth
     */
    public function __construct(
        ?Target $target = null,
        public readonly int $dispatchDepth = 512,
        public readonly bool $indent = false,
        public readonly Precision $precision = new Precision(),
    ) {
        if ($dispatchDepth < 0) {
            throw new \InvalidArgumentException("the dispatch depth must be 0 or more, not $dispatchDepth");
        }
        $this->target = $target ?? Platform::host()->bestTarget();
    }

    /** @return list<string> */
    public function toArgs(): array
    {
        $args = ['--target', $this->target->value, '--dispatch-depth', (string) $this->dispatchDepth];
        if ($this->indent) {
            $args[] = '--indent';
        }

        return [...$args, ...$this->precision->toArgs()];
    }
}
