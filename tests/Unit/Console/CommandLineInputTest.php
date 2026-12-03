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

namespace UnWasm\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnWasm\Console\Application;
use UnWasm\Console\CommandLineInput;

#[CoversClass(CommandLineInput::class)]
final class CommandLineInputTest extends TestCase
{
    public function testEndsOptionsAtTheModule(): void
    {
        $input = self::bound(['--dir', 'data', 'app.wasm', '--verbose', '--', '-x', '--dir']);

        self::assertSame('app.wasm', $input->getArgument('module'));
        self::assertSame(['--verbose', '--', '-x', '--dir'], $input->getArgument('args'));
        self::assertSame(['data'], $input->getOption('dir'));
    }

    public function testTakesOptionsBeforeTheModule(): void
    {
        $input = self::bound(['--engine', 'php', '--no-download', '--', 'app.wasm']);

        self::assertSame('app.wasm', $input->getArgument('module'));
        self::assertSame('php', $input->getOption('engine'));
        self::assertTrue($input->getOption('no-download'));
    }

    /** @param list<string> $args after `unwasm run` */
    private static function bound(array $args): CommandLineInput
    {
        $command = (new Application())->find('run');
        $command->mergeApplicationDefinition();
        $input = new CommandLineInput(['unwasm', 'run', ...$args]);
        $input->bind($command->getDefinition());

        return $input;
    }
}
