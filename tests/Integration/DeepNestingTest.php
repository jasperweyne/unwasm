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

namespace UnWasm\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Platform;
use UnWasm\Tests\TestCompiler;

/**
 * Block chains nested beyond what PHP's parser accepts (about 3,300 levels)
 * compile to dispatch regions: a `switch` in a `while (true)`, one case per
 * block end, so the nesting stays constant.
 */
final class DeepNestingTest extends TestCase
{
    private const BLOCKS = 5000;

    public function testDeepBlockChainRuns(): void
    {
        // run(n): branch to block n, then every later block end adds its index
        $wat = '(module (func (export "run") (param i32) (result i32) (local i32)'
            .str_repeat('block ', self::BLOCKS)
            .'(br_table '.implode(' ', range(0, self::BLOCKS - 1)).' (local.get 0))';
        for ($i = 0; $i < self::BLOCKS; ++$i) {
            $wat .= " end (local.set 1 (i32.add (local.get 1) (i32.const $i)))";
        }
        $wat .= ' (local.get 1)))';

        $instance = (new Linker())->instantiate(TestCompiler::get()->module($wat, Platform::host()->bestTarget()));

        $sum = fn (int $from): int => array_sum(range($from, self::BLOCKS - 1));
        self::assertSame($sum(0), $instance->invoke('run', 0));
        self::assertSame($sum(4321), $instance->invoke('run', 4321));
        self::assertSame(self::BLOCKS - 1, $instance->invoke('run', -1));
    }
}
