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

namespace UnWasm\Tests;

use PHPUnit\Framework\Assert;
use UnWasm\Engine\Node\Node;

/**
 * Node.js for the tests: the one Node::find() finds, with the working directory
 * of the tests (TestWorkspace); skips the test where there is none.
 */
final class TestNode
{
    private static ?Node $instance = null;

    public static function get(): Node
    {
        return self::$instance ??= Node::find(TestWorkspace::get())
            ?? Assert::markTestSkipped(sprintf('no Node.js %d or newer installed', Node::MINIMUM_VERSION));
    }
}
