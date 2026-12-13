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
use Psr\Log\NullLogger;
use UnWasm\Compiler\Build\CompilerBuild;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Compiler\Compiler;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Target;
use UnWasm\Tests\TestBuild;
use UnWasm\Workspace;

/** Generated classes record their code version; the runtime checks it. */
final class CodeVersionTest extends TestCase
{
    private const WAT = '(module (func (export "one") (result i32) (i32.const 1)))';

    public function testRunsTheCurrentVersion(): void
    {
        $class = self::compile('Current', static fn (string $code): string => $code);
        self::assertSame(CompiledModule::MAX_CODE_VERSION, $class::CODE_VERSION);
        self::assertSame(1, (new Linker())->instantiate($class)->invoke('one'));
    }

    public function testRefusesANewerVersion(): void
    {
        $newer = CompiledModule::MAX_CODE_VERSION + 1;
        $class = self::compile('Newer', static fn (string $code): string => preg_replace(
            '/CODE_VERSION = \d+;/',
            "CODE_VERSION = $newer;",
            $code,
        ) ?? '');
        $this->expectException(LinkException::class);
        $this->expectExceptionMessage("generated code version $newer; this runtime runs versions");
        (new Linker())->instantiate($class);
    }

    public function testRefusesClassesFromBeforeVersioning(): void
    {
        $class = self::compile('Unversioned', static fn (string $code): string => preg_replace(
            '/\n\s*public const CODE_VERSION = \d+;/',
            '',
            $code,
        ) ?? '');
        self::assertSame(0, $class::CODE_VERSION, 'inherited from CompiledModule');
        $this->expectException(LinkException::class);
        (new Linker())->instantiate($class);
    }

    public function testCompilerChecksTheVersion(): void
    {
        $native = TestBuild::get();
        $workspace = Workspace::memory();
        $class = (new Compiler($native, new CompileOptions(Target::Int32), new NullLogger(), $workspace))->load(self::WAT);
        self::assertSame(CompiledModule::MAX_CODE_VERSION, $class::CODE_VERSION);

        // a compiler that emits a version this runtime does not run
        $newer = new class($native) implements CompilerBuild {
            public function __construct(private readonly CompilerBuild $native)
            {
            }

            public function run(array $args, string $input): string
            {
                // as long as the version it replaces: the output gives each
                // file's length
                return preg_replace('/CODE_VERSION = \d;/', 'CODE_VERSION = 9;', $this->native->run($args, $input)) ?? '';
            }

            public function version(): string
            {
                return 'newer:'.$this->native->version();
            }
        };
        $this->expectException(LinkException::class);
        (new Compiler($newer, new CompileOptions(Target::Int32), new NullLogger(), $workspace))->load(self::WAT);
    }

    /**
     * Compiles the test module to a class, edits its code and loads it.
     *
     * @param \Closure(string): string $edit
     *
     * @return class-string<CompiledModule>
     */
    private static function compile(string $name, \Closure $edit): string
    {
        /** @var class-string<CompiledModule> $class */
        $class = "UnWasm\\Tests\\CodeVersion\\$name";
        if (!class_exists($class, false)) {
            $files = (new Compiler(TestBuild::get(), new CompileOptions(Target::Int32), workspace: Workspace::memory()))->compile(self::WAT, $class);
            $files["$name.php"] = $edit($files["$name.php"]);
            foreach ($files as $code) {
                // eval the code without its open tag: PHP 8.2 rejects closing
                // the tag first, as inline output before declare(strict_types=1)
                eval((string) preg_replace('/^<\?php\s*/', '', $code));
            }
        }

        return $class;
    }
}
