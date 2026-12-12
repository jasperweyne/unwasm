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

namespace UnWasm\Tests\Wast;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnWasm\Compiler\CompileException;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Tests\TestCompiler;

/**
 * Runs each .wast script of a directory (and its subdirectories) as one PHPUnit
 * test: the TestCompiler turns it into a script plan, which the Runner executes.
 *
 * A concrete class names its scripts (scriptDir()), target and compiler
 * arguments; its short name, without "Test", keeps the namespaces of its plans
 * apart from those of other classes.
 */
abstract class WastTestCase extends TestCase
{
    /**
     * Compiler target (`--target`): "int64" or "int32".
     *
     * @var string
     */
    protected const TARGET = 'int64';

    /**
     * Extra compiler arguments.
     *
     * @var list<string>
     */
    protected const COMPILER_ARGS = [];

    /**
     * Failing assertions that are expected, keyed by "<script>:<line>"; the
     * value is the command type.
     *
     * @var array<string, string>
     */
    protected const KNOWN_DEVIATIONS = [];

    abstract protected static function scriptDir(): string;

    /**
     * Without scripts (a submodule that is not checked out), one entry with no
     * file, which the test skips.
     *
     * A script's name (its data set: the key) keys its KNOWN_DEVIATIONS and the
     * namespace of its classes.
     *
     * @return iterable<string, array{string}> script name (its path below
     *                                         scriptDir(), without extension)
     *                                         => file
     */
    public static function scripts(): iterable
    {
        $dir = static::scriptDir();
        $files = [...glob("$dir/*.wast") ?: [], ...glob("$dir/*/*.wast") ?: []];
        sort($files);
        foreach ($files as $file) {
            yield substr($file, strlen($dir) + 1, -strlen('.wast')) => [$file];
        }
        if ([] === $files) {
            yield 'no scripts' => [''];
        }
    }

    /** The runner of a script; a subclass adds hosts or options. */
    protected static function runner(): Runner
    {
        return new Runner();
    }

    #[DataProvider('scripts')]
    public function testScript(string $wast): void
    {
        if ('' === $wast) {
            self::markTestSkipped(sprintf('no .wast scripts in %s: a submodule that is not checked out? (tests/checkout-suites.sh checks them out)', static::scriptDir()));
        }
        if (!Platform::host()->supports(Target::from(static::TARGET))) {
            self::markTestSkipped(sprintf('code for the %s target does not run on this PHP build', static::TARGET));
        }
        $name = (string) $this->dataName();
        $plan = require self::plan($name, $wast);
        self::assertIsArray($plan);

        $runner = static::runner();
        $runner->run($plan);

        // a known deviation by line and command, also in a thread
        $runner->failures = array_values(array_filter($runner->failures, function (string $failure) use ($name): bool {
            return 1 !== preg_match('/^(?:thread \S+: )*line (\d+) \((\w+)\)/', $failure, $m)
                || (static::KNOWN_DEVIATIONS["$name:$m[1]"] ?? null) !== $m[2];
        }));

        $summary = sprintf('%d passed, %d failed, %d skipped', $runner->passed, count($runner->failures), count($runner->skipped));
        $details = array_slice(array_merge($runner->failures, array_map(fn ($s) => "skipped $s", $runner->skipped)), 0, 40);
        self::assertSame([], array_merge($runner->failures, $runner->skipped), $summary."\n".implode("\n", $details));
    }

    /**
     * The namespace of a script's classes: by this class's short name, without
     * "Test".
     */
    private static function namespace(string $name): string
    {
        $variant = preg_replace('/Test$/', '', (new \ReflectionClass(static::class))->getShortName());

        return sprintf('UnWasm\\Wast\\%s\\T_%s', $variant, preg_replace('/\W/', '_', $name));
    }

    private static function plan(string $name, string $wast): string
    {
        $args = ['wast', '--namespace', self::namespace($name), '--target', static::TARGET, ...static::COMPILER_ARGS];
        try {
            return TestCompiler::get()->file($args, (string) file_get_contents($wast));
        } catch (CompileException $e) {
            self::fail("compiling $name.wast failed: {$e->getMessage()}");
        }
    }
}
