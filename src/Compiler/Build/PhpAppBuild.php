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

use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Wasi\Wasi;
use UnWasm\Workspace;

/**
 * The WASI build compiled to PHP, run as a command with the runtime's WASI on
 * memory streams.
 *
 * The class is loaded on first use, so a module found in the workspace costs
 * nothing; it is large (load it from a file that OPcache can cache).
 */
final class PhpAppBuild implements CompilerBuild
{
    /**
     * @param string    $file      PHP file declaring the compiler class
     * @param string    $class     the compiler class, which $file declares
     * @param Workspace $workspace keeps its version (see {@see BuildVersion})
     */
    public function __construct(
        public readonly string $file,
        public readonly string $class,
        private readonly Workspace $workspace = new Workspace(),
    ) {
    }

    /**
     * The build in var/selfhost/ for a target (by default the best one for this
     * host); null when it has not been built (`composer build:selfhost`).
     */
    public static function bundled(?Target $target = null, Workspace $workspace = new Workspace()): ?self
    {
        $target ??= Platform::host()->bestTarget();
        $file = dirname(__DIR__, 3)."/var/selfhost/compiler-wasi-{$target->value}/Compiler.php";
        $class = 'UnWasm\\SelfHosted\\Wasi\\'.ucfirst($target->value).'\\Compiler';

        return is_file($file) ? new self($file, $class, $workspace) : null;
    }

    public function run(array $args, string $input): string
    {
        if (!class_exists($this->class, false)) {
            require_once $this->file;
        }
        $class = $this->class;
        if (!is_a($class, CompiledModule::class, true)) {
            throw new \RuntimeException("{$this->file} does not declare the compiler class $class");
        }
        [$stdin, $stdout, $stderr] = [self::memory($input), self::memory(''), self::memory('')];
        $wasi = new Wasi(['unwasm', ...NativeBuild::commandLine($args)], [], [], $stdin, $stdout, $stderr);
        $linker = new Linker();
        $linker->register(Wasi::MODULE, $wasi);
        try {
            $status = $wasi->start($linker->instantiate($class));
        } catch (Trap $trap) {
            // a panic: the build aborts, as the native binary exits with 101
            $status = 101;
            fwrite($stderr, $trap->getMessage());
        }
        rewind($stdout);
        rewind($stderr);

        return NativeBuild::output($status, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr));
    }

    public function version(): string
    {
        return BuildVersion::of($this, $this->file, $this->workspace);
    }

    /** @return resource */
    private static function memory(string $contents): mixed
    {
        $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('cannot open a memory stream');
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }
}
