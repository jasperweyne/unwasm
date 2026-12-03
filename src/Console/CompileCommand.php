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

namespace UnWasm\Console;

use Symfony\Component\Console\Command\Command as ConsoleCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use UnWasm\Compiler\Compiler;
use UnWasm\Compiler\NativeCompiler;
use UnWasm\Compiler\NodeAppCompiler;
use UnWasm\Compiler\NodeLibCompiler;
use UnWasm\Compiler\PhpAppCompiler;
use UnWasm\Compiler\PhpLibCompiler;
use UnWasm\Compiler\WasmtimeAppCompiler;
use UnWasm\Compiler\WasmtimeLibCompiler;
use UnWasm\Engine\PhpEngine;
use UnWasm\Workspace;

/**
 * `unwasm compile`: compiles modules to PHP ahead of time, into the workspace,
 * so running them as PHP (`run`, PhpEngine) loads them instead; or one module
 * to a class of its own (--class, -o), as for a library that ships it.
 */
final class CompileCommand extends ConsoleCommand
{
    /** The class of -o without --class, as in the native binary. */
    private const CLASS_NAME = 'WasmModule\\Module';

    public function __construct()
    {
        parent::__construct('compile');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Compile modules to PHP: into the workspace that run loads them from, or to a class file')
            ->setHelp(<<<'TXT'
                Compiles modules to PHP and keeps them, as run does on first use when it
                runs a module compiled to PHP: in the workspace (code/). Give run the same
                compile options and workspace (--workspace) to load them from there
                (PhpEngine in PHP code: the same CompileOptions and Workspace). -v prints
                the class of each module.

                With --class or -o, it writes one module as a class of its own instead: to
                the standard output, or to the file given with -o.
                TXT)
            ->addArgument('modules', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'the modules (.wasm or .wat); - for the standard input')
            ->addOption('class', null, InputOption::VALUE_REQUIRED, 'write the module as this class (fully qualified) instead of to the workspace')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'write the class to this file (default: the standard output; class: '.self::CLASS_NAME.')');
        WorkspaceInput::configure($this);
        CompileOptionsInput::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $modules */
        $modules = $input->getArgument('modules');
        $file = $input->getOption('output');
        $class = $input->getOption('class');
        assert((null === $file || is_string($file)) && (null === $class || is_string($class)));
        $toClass = null !== $class || null !== $file;
        if ($toClass && count($modules) > 1) {
            return Errors::report('a class (--class, -o) is one module');
        }
        // the self-hosted compiler needs memory as it would natively
        ini_set('memory_limit', '-1');

        return Errors::catch(static function () use ($input, $output, $modules, $file, $class, $toClass): int {
            $workspace = WorkspaceInput::read($input);
            $php = new PhpEngine(self::compiler($workspace), CompileOptionsInput::read($input), workspace: $workspace);
            if (!$toClass) {
                foreach ($modules as $module) {
                    $output->writeln("$module: {$php->load(self::read($module))}", OutputInterface::VERBOSITY_VERBOSE);
                }

                return self::SUCCESS;
            }
            $code = $php->compile(self::read($modules[0]), $class ?? self::CLASS_NAME);
            if (null === $file) {
                $output->write($code, false, OutputInterface::OUTPUT_RAW);
            } elseif (false === @file_put_contents($file, $code)) {
                return Errors::report("cannot write $file");
            }

            return self::SUCCESS;
        });
    }

    /**
     * The fastest compiler available: the native binary, else a build in
     * Wasmtime (the library build, else the WASI build), else in Node.js, else
     * compiled to PHP (the same order). All produce the same output.
     */
    private static function compiler(Workspace $workspace): Compiler
    {
        return NativeCompiler::find($workspace) ?? WasmtimeLibCompiler::find($workspace) ?? WasmtimeAppCompiler::find($workspace)
            ?? NodeLibCompiler::find($workspace) ?? NodeAppCompiler::find($workspace)
            ?? PhpLibCompiler::bundled(workspace: $workspace) ?? PhpAppCompiler::bundled(workspace: $workspace)
            ?? throw new \RuntimeException('no compiler available: build the native compiler or the self-hosted one (composer build:selfhost)');
    }

    /** @throws \RuntimeException when it cannot be read */
    private static function read(string $module): string
    {
        $wasm = '-' === $module ? stream_get_contents(\STDIN) : @file_get_contents($module);

        return false !== $wasm ? $wasm : throw new \RuntimeException("cannot read $module");
    }
}
