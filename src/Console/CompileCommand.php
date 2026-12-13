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
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Compiler\Compiler;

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
            ->setDescription('Compile webassembly modules to PHP')
            ->setHelp(<<<'TXT'
                Compiles webassembly modules to PHP and stores them in the workspace. If given
                the same settings, the run commands can use this compiled module.

                With --class or -o, it writes one module as a class of its own instead, in the
                directory given with -o (default: the current one): Class.php, and its
                functions in chunk classes of a file each, ClassChunkN.php, which load when
                one of their functions is first called, so a large module loads only what runs.
                TXT)
            ->addArgument('modules', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'the modules (.wasm or .wat); - for the standard input')
            ->addOption('class', null, InputOption::VALUE_REQUIRED, 'write the module as this class (fully qualified) instead of to the workspace')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'write the class to this directory (default: the current one; class: '.self::CLASS_NAME.')');
        WorkspaceInput::configure($this);
        CompileOptionsInput::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $logger = Errors::logger($output);
        if (null !== $status = OpcacheRestart::run(WorkspaceInput::read($input), $logger)) {
            return $status;
        }
        $workspace = WorkspaceInput::read($input, $logger);
        /** @var list<string> $modules */
        $modules = $input->getArgument('modules');
        $dir = $input->getOption('output');
        $class = $input->getOption('class');
        assert((null === $dir || is_string($dir)) && (null === $class || is_string($class)));
        $toClass = null !== $class || null !== $dir;
        if ($toClass && count($modules) > 1) {
            return Errors::report('a class (--class, -o) is one module');
        }
        // the self-hosted compiler needs memory as it would natively
        ini_set('memory_limit', '-1');

        return Errors::catch(static function () use ($input, $output, $logger, $workspace, $modules, $dir, $class, $toClass): int {
            $compiler = new Compiler(null, CompileOptionsInput::read($input), $logger, $workspace);
            if (!$toClass) {
                foreach ($modules as $module) {
                    $output->writeln("$module: {$compiler->load(self::read($module))}", OutputInterface::VERBOSITY_VERBOSE);
                }

                return self::SUCCESS;
            }
            foreach ($compiler->compile(self::read($modules[0]), $class ?? self::CLASS_NAME) as $path => $contents) {
                (new Filesystem())->dumpFile(($dir ?? '.')."/$path", $contents);
            }

            return self::SUCCESS;
        });
    }

    /** @throws \RuntimeException when it cannot be read */
    private static function read(string $module): string
    {
        $wasm = '-' === $module ? stream_get_contents(\STDIN) : @file_get_contents($module);

        return false !== $wasm ? $wasm : throw new \RuntimeException("cannot read $module");
    }
}
