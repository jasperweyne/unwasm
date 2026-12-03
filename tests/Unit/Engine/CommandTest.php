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

namespace UnWasm\Tests\Unit\Engine;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnWasm\Engine\Command;

#[CoversClass(Command::class)]
final class CommandTest extends TestCase
{
    public function testResolvesPreopenedDirectories(): void
    {
        $command = new Command(preopens: ['/' => __DIR__.'/..']);

        self::assertSame(['/' => dirname(__DIR__)], $command->preopens);
    }

    public function testGivesStdinAsAStream(): void
    {
        self::assertSame('in', stream_get_contents((new Command(stdin: 'in'))->stdinStream() ?? self::fail()));
        self::assertNull((new Command())->stdinStream());
    }

    public function testNeedsAProgramName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Command([]);
    }

    public function testRefusesAnInvalidVariableName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Command(env: ['A=B' => 'c']);
    }

    public function testRefusesAMissingDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Command(preopens: ['/' => __DIR__.'/no-such-directory']);
    }
}
