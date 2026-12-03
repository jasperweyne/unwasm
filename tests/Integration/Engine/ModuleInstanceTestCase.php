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

use PHPUnit\Framework\TestCase;
use UnWasm\Engine\ModuleInstance;
use UnWasm\Runtime\Exception\Trap;

/**
 * What every ModuleInstance must give alike: calls, results and memories, as a
 * module defines them.
 */
abstract class ModuleInstanceTestCase extends TestCase
{
    protected const WAT = '(module (memory (export "memory") 4) (memory (export "data") 1)
        (func (export "add") (param i32 i32) (result i32) (i32.add (local.get 0) (local.get 1)))
        (func (export "mix") (param i64 f32 f64) (result f64 i64 f32) (local.get 2) (local.get 0) (local.get 1))
        (func (export "store") (param i32 i32) (i32.store8 (local.get 0) (local.get 1)))
        (func (export "boom") unreachable))';

    public const FUNCTIONS = [
        'add' => [['i32', 'i32'], ['i32']],
        'mix' => [['i64', 'f32', 'f64'], ['f64', 'i64', 'f32']],
        'store' => [['i32', 'i32'], []],
        'boom' => [[], []],
    ];

    public const MEMORIES = ['memory', 'data'];

    abstract protected function instance(): ModuleInstance;

    public function testCallsFunctions(): void
    {
        $instance = $this->instance();

        self::assertSame([-3], $instance->call('add', 2, -5));
        self::assertSame([-2147483647 - 1], $instance->call('add', 2147483647, 1), 'i32 wraps');
        self::assertSame([2.25, -7, 1.5], $instance->call('mix', -7, 1.5, 2.25));
        self::assertSame([], $instance->call('store', 10, 65));
    }

    public function testReadsAndWritesMemory(): void
    {
        $instance = $this->instance();
        $instance->call('store', 10, 65);
        $instance->write(11, 'BC');
        $big = random_bytes(200000);
        $instance->write(1000, $big);

        self::assertSame("\0ABC\0", $instance->read(9, 5));
        self::assertSame($big, $instance->read(1000, 200000));
        self::assertSame('', $instance->read(0, 0));
    }

    public function testReadsAndWritesEachMemory(): void
    {
        $instance = $this->instance();
        $instance->write(5, 'data', 'data');
        $instance->write(5, 'main');

        self::assertSame('data', $instance->read(5, 4, 'data'));
        self::assertSame('main', $instance->read(5, 4));
        $instance->write(65532, 'last', 'data');
        self::assertSame('last', $instance->read(65532, 4, 'data'));
        try {
            $instance->read(65533, 4, 'data');
            self::fail('read past the end of the one-page memory');
        } catch (Trap) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $instance->read(0, 1, 'nope');
    }

    public function testTraps(): void
    {
        $instance = $this->instance();

        try {
            $instance->call('boom');
            self::fail('no trap');
        } catch (Trap) {
        }
        $this->expectException(Trap::class);
        $instance->read(4 * 65536 - 1, 2);
    }
}
