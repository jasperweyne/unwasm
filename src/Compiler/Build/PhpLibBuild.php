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

use UnWasm\Compiler\CompileException;
use UnWasm\Compiler\LibAbi;
use UnWasm\Engine\Php\PhpModuleInstance;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Workspace;

/**
 * The library build compiled to PHP.
 *
 * The class is loaded on first use, so a module found in the workspace costs
 * nothing; it is large (load it from a file that OPcache can cache).
 */
final class PhpLibBuild implements CompilerBuild
{
    private ?PhpModuleInstance $instance = null;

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
        $file = dirname(__DIR__, 3)."/var/selfhost/compiler-{$target->value}/Compiler.php";
        $class = 'UnWasm\\SelfHosted\\'.ucfirst($target->value).'\\Compiler';

        return is_file($file) ? new self($file, $class, $workspace) : null;
    }

    public function run(array $args, string $input): string
    {
        try {
            return LibAbi::run($this->instance(), $args, $input);
        } catch (CompileException $e) {
            if ($e->getPrevious() instanceof Trap) {
                // the instance is unusable after a panic
                $this->instance = null;
            }
            throw $e;
        }
    }

    public function version(): string
    {
        return BuildVersion::of($this, $this->file, $this->workspace);
    }

    private function instance(): PhpModuleInstance
    {
        if (null === $this->instance) {
            if (!class_exists($this->class, false)) {
                require_once $this->file;
            }
            $class = $this->class;
            if (!is_a($class, CompiledModule::class, true)) {
                throw new \RuntimeException("{$this->file} does not declare the compiler class $class");
            }
            $this->instance = new PhpModuleInstance((new Linker())->instantiate($class));
        }

        return $this->instance;
    }
}
