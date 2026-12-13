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

namespace UnWasm\Compiler\Build;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use UnWasm\Compiler\CompileException;
use UnWasm\Workspace;

/** Runs the native `unwasm` binary (`cargo build --release`). */
final class NativeBuild implements CompilerBuild
{
    /** @var array<string, bool> path => whether it runs */
    private static array $runs = [];

    /** @param Workspace $workspace keeps its version (see {@see BuildVersion}) */
    public function __construct(
        public readonly string $path,
        private readonly Workspace $workspace = new Workspace(),
    ) {
    }

    /**
     * The binary named by $UNWASM_COMPILER, else the build in this repository,
     * else `unwasm` on the PATH; null when there is none that runs here (a
     * binary for another architecture does not) or processes cannot be started.
     */
    public static function find(Workspace $workspace = new Workspace()): ?self
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $root = dirname(__DIR__, 3);
        $candidates = [
            getenv('UNWASM_COMPILER') ?: null,
            "$root/target/release/unwasm",
            "$root/target/debug/unwasm",
            (new ExecutableFinder())->find('unwasm'),
        ];
        foreach ($candidates as $candidate) {
            if (null !== $candidate && is_file($candidate) && is_executable($candidate) && self::runs($candidate)) {
                return new self($candidate, $workspace);
            }
        }

        return null;
    }

    public function run(array $args, string $input): string
    {
        $process = new Process([$this->path, ...self::commandLine($args)], input: $input, timeout: null);
        $status = $process->run();

        return self::output($status, $process->getOutput(), $process->getErrorOutput());
    }

    public function version(): string
    {
        return BuildVersion::of($this, $this->path, $this->workspace);
    }

    /**
     * The command line of the `unwasm` CLI for a request: the input after the
     * command and the output, both `-` (the standard input and output).
     *
     * @internal for the compilers that run the CLI
     *
     * @param list<string> $args
     *
     * @return list<string>
     */
    public static function commandLine(array $args): array
    {
        $command = array_shift($args) ?? '';

        return [$command, '-', '-o', '-', ...$args];
    }

    /**
     * The output of a run of the `unwasm` CLI. The CLI reports what it rejects
     * as `unwasm: message` with status 1; anything else (a crash, a binary that
     * does not run) is the host's problem.
     *
     * @internal for the compilers that run the CLI
     *
     * @throws CompileException when the compiler rejects the input
     */
    public static function output(int $status, string $stdout, string $stderr): string
    {
        if (1 === $status && str_starts_with($stderr, 'unwasm: ')) {
            throw new CompileException(trim(substr($stderr, strlen('unwasm: '))));
        }
        if (0 !== $status) {
            throw new \RuntimeException("the compiler failed (exit status $status): ".trim($stderr));
        }

        return $stdout;
    }

    private static function runs(string $path): bool
    {
        try {
            return self::$runs[$path] ??= 0 === (new Process([$path, '--help']))->run();
        } catch (\RuntimeException) {
            return self::$runs[$path] = false;
        }
    }
}
