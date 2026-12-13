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

namespace UnWasm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Engine\AutoEngine;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\NodeEngine;
use UnWasm\Engine\PhpEngine;
use UnWasm\Runtime\Target;
use UnWasm\UnWasm;
use UnWasm\Workspace;

#[CoversClass(UnWasm::class)]
final class UnWasmTest extends TestCase
{
    private const COMMAND = '(module (func (export "_start")))';

    public function testRunsACommandToItsEnd(): void
    {
        $engine = new RecordingEngine();
        $app = (new UnWasm($engine))->run(self::COMMAND, args: ['app', '-x'], stdin: 'in');

        self::assertSame('run', $engine->called);
        self::assertSame(self::COMMAND, $engine->wasm);
        self::assertSame(['app', '-x'], $engine->command?->args);
        self::assertSame('in', $engine->command->stdin);
        self::assertSame(3, $app->exitCode());
    }

    public function testRefusesCallsToACommandThatRan(): void
    {
        $app = (new UnWasm(new RecordingEngine()))->run(self::COMMAND);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('exit status 3');
        $app->call('_start');
    }

    public function testInstantiatesOtherModules(): void
    {
        $engine = new RecordingEngine();
        $functions = ['add' => [['i32', 'i32'], ['i32']]];
        $lib = (new UnWasm($engine))->run('(module (func (export "add") (param i32 i32) (result i32) unreachable)) ;; (export "_start")', $functions, ['lib']);

        self::assertSame('instantiate', $engine->called);
        self::assertSame($functions, $engine->functions);
        self::assertSame(['lib'], $engine->command?->args);
        self::assertNull($lib->exitCode());
    }

    public function testTellsCommandsInTheBinaryFormat(): void
    {
        // (module (memory (export "memory") 1) (func (export "_start"))), and
        // the same exporting "start"
        $command = "\0asm\x01\0\0\0\x01\x04\x01\x60\0\0\x03\x02\x01\0\x05\x03\x01\0\x01\x07\x13\x02\x06memory\x02\0\x06_start\0\0\x0a\x04\x01\x02\0\x0b";
        $engine = new RecordingEngine();
        $unwasm = new UnWasm($engine);

        $unwasm->run($command);
        self::assertSame('run', $engine->called);
        $unwasm->run(str_replace("\x13\x02\x06memory\x02\0\x06_start", "\x12\x02\x06memory\x02\0\x05start", $command));
        self::assertSame('instantiate', $engine->called);
    }

    public function testRunsAFileWithItsPathAsTheProgramName(): void
    {
        $engine = new RecordingEngine();
        (new UnWasm($engine))->runFile(__FILE__, [], ['--verbose'], ['A' => 'b'], ['/' => __DIR__]);

        self::assertSame(file_get_contents(__FILE__), $engine->wasm);
        self::assertNotNull($engine->command);
        self::assertSame([__FILE__, '--verbose'], $engine->command->args);
        self::assertSame(['A' => 'b'], $engine->command->env);
        self::assertSame(['/' => __DIR__], $engine->command->preopens);
    }

    public function testTakesEnginesByName(): void
    {
        self::assertInstanceOf(AutoEngine::class, (new UnWasm())->engine());
        self::assertInstanceOf(PhpEngine::class, (new UnWasm('php'))->engine());
        if (null !== Node::find()) {
            self::assertInstanceOf(NodeEngine::class, (new UnWasm('node'))->engine());
        }
    }

    public function testCompilesToPhpWithTheOptionsGiven(): void
    {
        $options = new CompileOptions(Target::Int32, dispatchDepth: 0);
        $engine = (new UnWasm('php', $options, workspace: Workspace::memory()))->engine();

        self::assertInstanceOf(PhpEngine::class, $engine);
        self::assertSame($options, $engine->compiler->options);
    }

    public function testRunsInTheFirstAvailableOfAList(): void
    {
        $engine = new RecordingEngine();
        $unwasm = new UnWasm([$engine, ...UnWasm::SANDBOXED]);

        self::assertInstanceOf(AutoEngine::class, $unwasm->engine());
        self::assertSame(3, $unwasm->run(self::COMMAND)->exitCode());
        self::assertSame(self::COMMAND, $engine->wasm);
    }

    public function testRefusesAClientWithoutARequestFactory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new UnWasm(client: self::createStub(ClientInterface::class));
    }

    public function testReportsAnUnreadableFile(): void
    {
        $this->expectException(\RuntimeException::class);
        (new UnWasm(new RecordingEngine()))->runFile(__DIR__.'/no-such-module.wasm');
    }
}
