<?php

/*
 * Copyright 2021-2026 Jasper Weyne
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

namespace UnWasm\Runtime\Exception;

use UnWasm\Runtime\Extern\Tag;
use UnWasm\Runtime\SplitAbi;

/**
 * A WebAssembly exception (`throw`), which is also the value of an exnref.
 * Unlike a Trap it can be caught by WebAssembly code.
 *
 * The payload is kept in the calling convention of the code that threw it (see
 * {@see \UnWasm\Runtime\Extern\FuncRef}): split, with every i64 as two ints, or
 * not.
 */
final class WasmException extends \RuntimeException
{
    /** @param list<mixed> $values */
    public function __construct(
        public readonly Tag $tag,
        private readonly array $values,
        private readonly bool $split,
    ) {
        parent::__construct('uncaught exception');
    }

    /**
     * The payload in the given calling convention.
     *
     * @return list<mixed>
     */
    public function values(bool $split): array
    {
        if ($split === $this->split) {
            return $this->values;
        }
        [$params] = SplitAbi::signature($this->tag->type);

        return $split ? SplitAbi::splitValues($params, $this->values) : SplitAbi::joinValues($params, $this->values);
    }
}
