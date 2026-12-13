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
use UnWasm\Compiler\Build\NativeBuild;
use UnWasm\Compiler\Build\NodeAppBuild;
use UnWasm\Compiler\Build\NodeLibBuild;
use UnWasm\Compiler\Build\PhpAppBuild;
use UnWasm\Compiler\Build\PhpLibBuild;
use UnWasm\Compiler\Build\WasmtimeAppBuild;
use UnWasm\Compiler\Build\WasmtimeLibBuild;
use UnWasm\Engine\AutoEngine;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\PhpEngine;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Tests\Integration\Engine\EngineTestCase;
use UnWasm\UnWasm;
use UnWasm\Workspace;

/**
 * Without a workspace directory, only PHP runs modules, keeping nothing on disk.
 */
final class WithoutDirectoryTest extends TestCase
{
    public function testRunsModulesInPhp(): void
    {
        if (null === PhpLibBuild::bundled(workspace: Workspace::memory()) && null === PhpAppBuild::bundled(workspace: Workspace::memory())) {
            self::markTestSkipped('no self-hosted compiler (composer build:selfhost)');
        }
        $stdout = fopen('php://memory', 'w+') ?: throw new \RuntimeException('no memory stream');

        $status = (new UnWasm(workspace: Workspace::memory()))->runFile(EngineTestCase::FIXTURES.'/basics.wat', preopens: ['/' => EngineTestCase::FIXTURES], stdout: $stdout)->exitCode();

        rewind($stdout);
        self::assertSame(7, $status);
        self::assertSame("hello\n", stream_get_contents($stdout));
        self::assertInstanceOf(PhpEngine::class, (new AutoEngine(workspace: Workspace::memory()))->engine());
    }

    public function testFindsNoRuntimeToRunThem(): void
    {
        self::assertNull(Wasmtime::find(Workspace::memory()));
        self::assertNull(Node::find(Workspace::memory()));
        self::assertNull(WasmtimeLibBuild::find(Workspace::memory()) ?? WasmtimeAppBuild::find(Workspace::memory()) ?? NodeLibBuild::find(Workspace::memory()) ?? NodeAppBuild::find(Workspace::memory()));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no engine available: node: the workspace has no directory; wasmtime: the workspace has no directory');
        (new AutoEngine(['node', 'wasmtime'], workspace: Workspace::memory()))->engine();
    }

    public function testCompilesWithTheNativeCompiler(): void
    {
        $compiler = NativeBuild::find(Workspace::memory()) ?? self::markTestSkipped('no native compiler');

        self::assertStringStartsWith('unwasm ', $compiler->version());
        self::assertStringContainsString('class M', $compiler->run(['compile', '--class', 'M'], '(module)'));
    }
}
