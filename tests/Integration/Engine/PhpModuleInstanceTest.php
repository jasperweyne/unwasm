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
use UnWasm\Engine\ModuleInstance;
use UnWasm\Engine\Php\PhpModuleInstance;
use UnWasm\Tests\TestCompiler;

#[CoversClass(PhpModuleInstance::class)]
final class PhpModuleInstanceTest extends ModuleInstanceTestCase
{
    protected function instance(): ModuleInstance
    {
        return TestCompiler::get()->phpEngine()->instantiate(self::WAT);
    }
}
