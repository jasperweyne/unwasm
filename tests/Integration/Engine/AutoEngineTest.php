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
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use UnWasm\Engine\AutoEngine;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\NodeEngine;
use UnWasm\Engine\PhpEngine;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Engine\WasmtimeEngine;
use UnWasm\Tests\TestCompiler;
use UnWasm\Tests\TestWasmtime;
use UnWasm\Tests\TestWorkspace;
use UnWasm\Tests\Wabt;
use UnWasm\Workspace;

/**
 * UnWasmTest runs engines of your own, and PhpEngine with the options given,
 * through AutoEngine.
 */
#[CoversClass(AutoEngine::class)]
final class AutoEngineTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/unwasm-autoengine-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTakesWasmtimeWhereItIsInstalled(): void
    {
        $wasmtime = TestWasmtime::get();
        $engine = (new AutoEngine(['wasmtime', 'php'], workspace: TestWorkspace::get()))->engine();

        self::assertInstanceOf(WasmtimeEngine::class, $engine);
        if (false === getenv('UNWASM_WASMTIME')) {
            self::assertSame($wasmtime->path, $engine->wasmtime->path);
        }
    }

    public function testFallsBackToPhpWithoutWasmtime(): void
    {
        $this->skipWhereWasmtimeIsElsewhere();

        $engine = (new AutoEngine(['wasmtime', TestCompiler::get()->phpEngine()], workspace: new Workspace($this->directory)))->engine();

        self::assertInstanceOf(PhpEngine::class, $engine);
    }

    public function testDoesNotRetryAFailedDownloadForADay(): void
    {
        $this->skipWhereWasmtimeIsElsewhere();
        if (!function_exists('proc_open') || null === Wasmtime::hostPlatform()) {
            self::markTestSkipped('Wasmtime is not downloaded here');
        }
        $request = self::createStub(RequestInterface::class);
        $request->method('withHeader')->willReturnSelf();
        $requests = self::createStub(RequestFactoryInterface::class);
        $requests->method('createRequest')->willReturn($request);
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())->method('sendRequest')
            ->willThrowException(new class('offline') extends \RuntimeException implements ClientExceptionInterface {});
        $engine = fn (): AutoEngine => new AutoEngine(['wasmtime', TestCompiler::get()->phpEngine()], client: $client, requests: $requests, workspace: new Workspace($this->directory));

        $picked = [$engine()->engine(), $engine()->engine()];

        self::assertContainsOnlyInstancesOf(PhpEngine::class, $picked, 'no second download');
    }

    public function testTakesNodeFirstForTheBinaryFormat(): void
    {
        if (null === Node::find()) {
            self::markTestSkipped(sprintf('no Node.js %d or newer', Node::MINIMUM_VERSION));
        }
        $php = TestCompiler::get()->phpEngine();
        $engine = new AutoEngine(['node', $php]);

        self::assertInstanceOf(NodeEngine::class, $engine->engine());
        self::assertInstanceOf(NodeEngine::class, $engine->engine("\0asm\x01\0\0\0"));
        self::assertSame($php, $engine->engine('(module)'), 'the text format goes on to the next engine');
    }

    public function testTakesNoNodeOrWasmtimeForThreads(): void
    {
        $php = TestCompiler::get()->phpEngine();
        $engines = [new WasmtimeEngine(TestWasmtime::get()), $php];
        if (null !== ($node = Node::find())) {
            array_unshift($engines, new NodeEngine($node));
        }
        $threads = Wabt::binary((string) file_get_contents(EngineTestCase::FIXTURES.'/threads.wat'));

        self::assertSame($php, (new AutoEngine($engines))->engine($threads));
    }

    public function testSaysWhyNoEngineIsAvailable(): void
    {
        $this->skipWhereWasmtimeIsElsewhere();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no engine available: wasmtime: none installed, and no HTTP client to download one');
        (new AutoEngine(['wasmtime'], workspace: new Workspace($this->directory)))->engine();
    }

    public function testRefusesAnUnknownEngine(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("unknown engine 'fast': node, wasmtime, php");
        new AutoEngine(['fast']);
    }

    private function skipWhereWasmtimeIsElsewhere(): void
    {
        if (false !== getenv('UNWASM_WASMTIME') || null !== (new ExecutableFinder())->find('wasmtime')) {
            self::markTestSkipped('a Wasmtime is on the PATH or named by $UNWASM_WASMTIME');
        }
    }
}
