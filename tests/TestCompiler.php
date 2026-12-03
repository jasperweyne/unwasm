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
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use UnWasm\Compiler\CompileException;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Compiler\Compiler;
use UnWasm\Compiler\NativeCompiler;
use UnWasm\Engine\PhpEngine;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Workspace;

/**
 * The compiler of the tests: the native compiler built from this repository's
 * source, with its output cached.
 *
 * The first use in a test run brings the build up to date with
 * `cargo build --release` (a no-op when it is); processes started by the run,
 * such as PHPUnit's separate processes, inherit that it was done.
 * $UNWASM_COMPILER names a binary to use instead, as it is.
 *
 * Output is cached under var/tests, by the content of the binary and the
 * request. Where the binary does not run (x86-64 in the 32-bit Docker container,
 * which has no cargo either) that cache still serves: run the tests on the host
 * first.
 */
final class TestCompiler implements Compiler
{
    private static ?self $instance = null;

    private ?bool $runs = null;

    private function __construct(
        private readonly NativeCompiler $native,
        private readonly string $build,
    ) {
    }

    /** The compiler; skips the test when there is none. */
    public static function get(): self
    {
        if (null !== self::$instance) {
            return self::$instance;
        }
        $root = dirname(__DIR__);
        $path = getenv('UNWASM_COMPILER') ?: null;
        if (null === $path) {
            self::build($root, ['build', '--release']);
            $path = "$root/target/release/unwasm";
        }
        if (!is_file($path)) {
            Assert::markTestSkipped('native compiler not built: run `cargo build --release`');
        }

        return self::$instance = new self(new NativeCompiler($path), substr(hash_file('xxh128', $path) ?: '', 0, 12));
    }

    /**
     * The compiler's WASI build (for Wasmtime), built from source like the
     * native one; skips the test when there is none.
     */
    public static function wasiModule(): string
    {
        $root = dirname(__DIR__);
        self::build($root, ['build', '--release', '--bin', 'unwasm', '--target', 'wasm32-wasip1']);
        $path = "$root/target/wasm32-wasip1/release/unwasm.wasm";

        return is_file($path) ? $path : Assert::markTestSkipped('the WASI build of the compiler is missing: run `composer build:wasm`');
    }

    /**
     * The compiler's library build (production: without `.wast` support), built
     * from source like the native one; skips the test when there is none.
     */
    public static function libModule(): string
    {
        $root = dirname(__DIR__);
        // the command of `composer build:wasm`
        self::build($root, ['rustc', '-p', 'unwasm-compiler', '--lib', '--crate-type', 'cdylib', '--target', 'wasm32-unknown-unknown', '--profile', 'selfhost', '--no-default-features']);
        $path = "$root/target/wasm32-unknown-unknown/selfhost/unwasm_compiler.wasm";

        return is_file($path) ? $path : Assert::markTestSkipped('the library build of the compiler is missing: run `composer build:wasm`');
    }

    public function run(array $args, string $input): string
    {
        return (string) file_get_contents($this->file($args, $input));
    }

    public function id(): string
    {
        return "tests:{$this->build}";
    }

    /**
     * The output of a request (see {@see self::run()}), as a cached file.
     *
     * @param list<string> $args
     *
     * @throws CompileException cached too
     */
    public function file(array $args, string $input): string
    {
        $file = sprintf('%s/%s', $this->cacheDir(), hash('xxh128', implode("\0", $args)."\0\0".$input));
        if (is_file("$file.error")) {
            throw new CompileException((string) file_get_contents("$file.error"));
        }
        if (!is_file("$file.php")) {
            if (!$this->runs()) {
                Assert::markTestSkipped('not compiled yet, and the native compiler does not run here: run the tests on the host first');
            }
            try {
                $output = $this->native->run($args, $input);
            } catch (CompileException $e) {
                file_put_contents("$file.error", $e->getMessage());

                throw $e;
            }
            // written whole, then renamed: a concurrent reader never sees a part
            $tmp = "$file.".getmypid().'.tmp';
            file_put_contents($tmp, $output);
            rename($tmp, "$file.php");
        }

        return "$file.php";
    }

    /**
     * What a compiler makes of a request: its output, or "error: " and the
     * compile error, to compare with another compiler's.
     *
     * @param list<string> $args
     */
    public static function outcome(Compiler $compiler, array $args, string $input): string
    {
        try {
            return $compiler->run($args, $input);
        } catch (CompileException $e) {
            return 'error: '.$e->getMessage();
        }
    }

    /**
     * Compiles a module (wasm or text) to a class, and loads it.
     *
     * @return class-string<CompiledModule>
     */
    public function module(string $source, Target $target = Target::Int64): string
    {
        $class = sprintf('UnWasm\\Tests\\Compiled\\%s\\M%s', ucfirst($target->value), hash('xxh128', $source));
        require_once $this->file(['compile', '--class', $class, '--target', $target->value], $source);
        if (!is_a($class, CompiledModule::class, true)) {
            Assert::fail("$class is not a compiled module");
        }

        return $class;
    }

    /**
     * A PhpEngine on this compiler, storing code with the cached output; for
     * the host's best target by default.
     */
    public function phpEngine(?Target $target = null): PhpEngine
    {
        $target ??= Platform::host()->bestTarget();

        return new PhpEngine($this, new CompileOptions($target), workspace: new Workspace($this->cacheDir().'/work'));
    }

    /**
     * Builds from source once per test run, where cargo is available; an
     * environment variable marks the build as done, also for processes the run
     * starts.
     *
     * @param list<string> $args the cargo command (build or rustc), run quietly
     */
    private static function build(string $root, array $args): void
    {
        $built = 'UNWASM_TESTS_BUILT_'.hash('crc32b', implode(' ', $args));
        if (false !== getenv($built)) {
            return;
        }
        $home = getenv('HOME');
        $cargo = function_exists('proc_open')
            ? (new ExecutableFinder())->find('cargo', null, false !== $home ? ["$home/.cargo/bin"] : [])
            : null;
        if (null !== $cargo) {
            $process = new Process([$cargo, ...$args, '--quiet'], $root, timeout: null);
            if (0 !== $process->run()) {
                throw new \RuntimeException("cargo build failed:\n".$process->getErrorOutput());
            }
        }
        putenv("$built=1");
    }

    private function runs(): bool
    {
        try {
            return $this->runs ??= 0 === (new Process([$this->native->path, '--help']))->run();
        } catch (\RuntimeException) {
            return $this->runs = false;
        }
    }

    /** The cache directory of this build; those of other builds are removed. */
    private function cacheDir(): string
    {
        $base = dirname(__DIR__).'/var/tests';
        $dir = "$base/{$this->build}";
        if (!is_dir($dir)) {
            $filesystem = new Filesystem();
            $filesystem->remove(glob("$base/*") ?: []);
            $filesystem->mkdir($dir);
        }

        return $dir;
    }
}
