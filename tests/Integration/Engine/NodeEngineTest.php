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
use UnWasm\Compiler\CompileException;
use UnWasm\Engine\Command;
use UnWasm\Engine\Engine;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\NodeEngine;
use UnWasm\Tests\TestNode;
use UnWasm\Tests\TestWorkspace;
use UnWasm\Tests\Wabt;

#[CoversClass(NodeEngine::class)]
#[CoversClass(Node::class)]
final class NodeEngineTest extends EngineTestCase
{
    protected function engine(): Engine
    {
        return new NodeEngine(TestNode::get());
    }

    protected function module(string $wat): string
    {
        return Wabt::binary($wat);
    }

    public function testRefusesTheTextFormat(): void
    {
        $this->expectException(CompileException::class);
        $this->expectExceptionMessage('Node.js runs modules in the binary format only');
        $this->engine()->run('(module)', new Command());
    }

    public function testReportsWhyAModuleDoesNotCompile(): void
    {
        $this->expectException(CompileException::class);
        $this->expectExceptionMessageMatches('/type mismatch|expected 1 elements/i');
        $this->engine()->run(Wabt::binary('(module (func (result i32)))'), new Command());
    }

    public function testFindsANewEnoughNode(): void
    {
        $node = TestNode::get();

        self::assertGreaterThanOrEqual(Node::MINIMUM_VERSION, (int) $node->version());
        self::assertSame('', (new Node('/nonexistent/node', TestWorkspace::get()))->version());
    }

    public function testRunsThreads(): void
    {
        $this->expectException(CompileException::class);
        $this->expectExceptionMessage('Node.js runs no wasi-threads modules');
        $this->engine()->run($this->module((string) file_get_contents(self::FIXTURES.'/threads.wat')), new Command());
    }
}
