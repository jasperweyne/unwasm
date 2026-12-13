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

namespace UnWasm\Tests\Integration\Build;

use PHPUnit\Framework\Attributes\CoversClass;
use UnWasm\Compiler\Build\CompilerBuild;
use UnWasm\Compiler\Build\NodeAppBuild;
use UnWasm\Compiler\Build\NodeLibBuild;
use UnWasm\Tests\TestBuild;
use UnWasm\Tests\TestNode;

/**
 * The compiler's builds in Node.js produce what the native compiler produces.
 */
#[CoversClass(NodeAppBuild::class)]
#[CoversClass(NodeLibBuild::class)]
final class NodeBuildTest extends RuntimeBuildTestCase
{
    protected static function compiler(string $build): CompilerBuild
    {
        return 'lib' === $build
            ? new NodeLibBuild(TestNode::get(), TestBuild::libModule())
            : new NodeAppBuild(TestNode::get(), TestBuild::wasiModule());
    }
}
