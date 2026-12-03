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
use UnWasm\Engine\PipeModuleInstance;
use UnWasm\Tests\Wabt;

/**
 * What an instance in a process (PipeModuleInstance) gives besides: checked
 * calls, any names, a fresh instance after a trap.
 */
#[CoversClass(PipeModuleInstance::class)]
abstract class PipeModuleInstanceTestCase extends ModuleInstanceTestCase
{
    /**
     * An instance of a module in the text format.
     *
     * @param array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                     $memories
     */
    abstract protected function instanceOf(string $wat, array $functions, array $memories = ['memory']): PipeModuleInstance;

    protected function setUp(): void
    {
        Wabt::testDriver();
    }

    protected function instance(): PipeModuleInstance
    {
        return $this->instanceOf(self::WAT, self::FUNCTIONS, self::MEMORIES);
    }

    public function testStartsAFreshInstanceAfterATrap(): void
    {
        $instance = $this->instance();
        $instance->write(0, 'state');
        try {
            $instance->call('boom');
        } catch (\RuntimeException) {
        }

        self::assertSame([2], $instance->call('add', 1, 1));
        self::assertSame("\0\0\0\0\0", $instance->read(0, 5));
    }

    public function testChecksCalls(): void
    {
        $instance = $this->instance();
        try {
            $instance->call('sub', 1, 2);
            self::fail('an undeclared function');
        } catch (\InvalidArgumentException $e) {
            self::assertSame("'sub' is not a declared function", $e->getMessage());
        }
        $this->expectExceptionMessage("'add' takes 2 arguments, not 1");
        $instance->call('add', 1);
    }

    public function testUsesOtherNames(): void
    {
        $wat = '(module (memory (export "memory") 1) (func (export "a\\\\b c") (result i32) (i32.const 5)))';

        self::assertSame([5], $this->instanceOf($wat, ['a\\b c' => [[], ['i32']]])->call('a\\b c'));
    }
}
