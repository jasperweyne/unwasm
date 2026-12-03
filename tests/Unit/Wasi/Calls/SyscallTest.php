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

namespace UnWasm\Tests\Unit\Wasi\Calls;

use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\Math\Target32\I64;
use UnWasm\Wasi\Calls\EnvironmentCalls;
use UnWasm\Wasi\Calls\FdCalls;
use UnWasm\Wasi\Calls\PathCalls;
use UnWasm\Wasi\Calls\PollCalls;
use UnWasm\Wasi\Calls\SockCalls;
use UnWasm\Wasi\Calls\Syscall;

/** The `#[Syscall]` signatures agree with the methods they mark. */
final class SyscallTest extends TestCase
{
    private const CLASSES = [EnvironmentCalls::class, FdCalls::class, PathCalls::class, PollCalls::class, SockCalls::class];

    public function testSignaturesMatchTheMethods(): void
    {
        $names = [];
        foreach (self::CLASSES as $class) {
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getAttributes(Syscall::class) as $attribute) {
                    $syscall = $attribute->newInstance();
                    $names[] = $syscall->name;
                    [$params, $results] = explode(':', $syscall->type);
                    $where = "$class::{$method->name} ({$syscall->name})";

                    $types = array_map(static fn (\ReflectionParameter $p): string => (string) $p->getType(), $method->getParameters());
                    $expected = array_map(static fn (string $c): string => 'I' === $c ? I64::class.'|int' : 'int', str_split($params, 1));
                    self::assertSame('' === $params ? [] : $expected, $types, "$where parameters");
                    self::assertSame('' === $results ? 'never' : 'void', (string) $method->getReturnType(), "$where result");
                    self::assertTrue($method->isPublic(), "$where is public");
                }
            }
        }
        sort($names);
        self::assertSame(array_values(array_unique($names)), $names, 'names are unique');
        self::assertCount(46, $names, 'all of WASI preview1');
    }
}
