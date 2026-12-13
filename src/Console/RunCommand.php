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
use Symfony\Component\HttpClient\Psr18Client;
use UnWasm\Engine\Command;
use UnWasm\UnWasm;

/**
 * `unwasm run`: runs a WASI command module with the standard streams of this
 * process and exits with its status.
 */
final class RunCommand extends ConsoleCommand
{
    public function __construct()
    {
        parent::__construct('run');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Run a WASI command module, by default in the first engine available')
            ->setHelp(<<<'TXT'
                Runs a WASI command module with the standard streams of this process and exits
                with its exit status. Options end at the module: what follows it is the module's
                own command line.

                --engine takes an engine, or a list of them (comma-separated) in order of
                preference, of which the module runs in the first available; auto is
                node,wasmtime,php:

                - node runs it in Node.js (22 or newer, where it is installed), in the binary
                  format only (a list goes on to the next engine for the text format). Its WASI
                  is no sandbox: for modules that are not trusted, take --engine=wasmtime,php.
                - wasmtime runs it in Wasmtime, when it is installed or can be downloaded.
                  Neither it nor node runs a module that spawns threads (wasi-threads): a list
                  goes on to the next engine for it.
                - php compiles it to PHP, with the options marked [php] (those of the compile
                  command), into the workspace (code/): a module compiled before (on an earlier
                  run, or by compile with the same compile options and workspace) is loaded from
                  there. Note that when running a module with this engine, compilation is also
                  done from PHP. If you want faster compilation, use the compile command first.
                TXT)
            ->addArgument('module', InputArgument::REQUIRED, 'the module (.wasm or .wat)')
            ->addArgument('args', InputArgument::IS_ARRAY, "the module's arguments")
            ->addOption('engine', null, InputOption::VALUE_REQUIRED, 'where it runs: node, wasmtime, php, a list of them (comma-separated) or auto', 'auto')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'preopen a host directory: HOST[::GUEST] (GUEST defaults to HOST)')
            ->addOption('env', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'set an environment variable: NAME=VALUE (none are inherited)')
            ->addOption('no-download', null, InputOption::VALUE_NONE, 'do not download Wasmtime');
        WorkspaceInput::configure($this);
        CompileOptionsInput::configure($this, '[php] ');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $logger = Errors::logger($output);
        if (null !== $status = OpcacheRestart::run(WorkspaceInput::read($input), $logger)) {
            return $status;
        }
        $workspace = WorkspaceInput::read($input, $logger);
        $module = $input->getArgument('module');
        $engine = $input->getOption('engine');
        assert(is_string($module) && is_string($engine));
        /** @var list<string> $args */
        $args = $input->getArgument('args');
        /** @var list<string> $dirs */
        $dirs = $input->getOption('dir');
        /** @var list<string> $vars */
        $vars = $input->getOption('env');
        $http = true === $input->getOption('no-download') ? null : new Psr18Client();

        $preopens = [];
        foreach ($dirs as $dir) {
            $parts = explode('::', $dir, 2);
            $preopens[$parts[1] ?? $parts[0]] = $parts[0];
        }
        $env = [];
        foreach ($vars as $var) {
            if (!str_contains($var, '=')) {
                return Errors::report("--env takes NAME=VALUE, not '$var'");
            }
            [$name, $value] = explode('=', $var, 2);
            $env[$name] = $value;
        }
        // compiled to PHP, a program needs memory as it would natively
        ini_set('memory_limit', '-1');

        $engines = explode(',', $engine);

        $wasm = @file_get_contents($module);
        if (false === $wasm) {
            return Errors::report("cannot read $module");
        }

        // any module runs, as a command: UnWasm::runFile() would instantiate one without _start
        return Errors::catch(static fn (): int => (new UnWasm(count($engines) > 1 ? $engines : $engine, CompileOptionsInput::read($input), client: $http, requests: $http, workspace: $workspace, logger: $logger))
            ->engine()->run($wasm, new Command([$module, ...$args], $env, $preopens, \STDIN, \STDOUT, \STDERR)));
    }
}
