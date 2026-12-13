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

namespace UnWasm\Tests\Integration\Engine;

use PHPUnit\Framework\Attributes\CoversClass;
use UnWasm\Engine\ModuleInstance;
use UnWasm\Engine\Php\PhpModuleInstance;
use UnWasm\Tests\TestBuild;

#[CoversClass(PhpModuleInstance::class)]
final class PhpModuleInstanceTest extends ModuleInstanceTestCase
{
    public function testWritesInPlace(): void
    {
        // many data segments, as compilers emit them, then as many writes,
        // in a 16 MiB memory: a copy of the memory for each took minutes
        $segments = implode(' ', array_map(static fn (int $i): string => sprintf('(data (i32.const %d) "seg%d")', $i * 4096, $i), range(0, 99)));
        $wat = "(module (memory (export \"memory\") 256) $segments)";
        $engine = TestBuild::get()->phpEngine();
        $engine->compiler->load($wat);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $instance = $engine->instantiate($wat);
        for ($i = 0; $i < 100; ++$i) {
            $instance->write($i * 4096 + 1000, "host$i");
        }

        self::assertLessThan(24 << 20, memory_get_peak_usage() - $before, 'the memory, and no second copy of it');
        self::assertSame('seg99', $instance->read(99 * 4096, 5));
        self::assertSame('host99', $instance->read(99 * 4096 + 1000, 6));
    }

    protected function instance(): ModuleInstance
    {
        return TestBuild::get()->phpEngine()->instantiate(self::WAT);
    }
}
