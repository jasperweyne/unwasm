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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use UnWasm\Workspace;

/**
 * The workspace on the command line (see {@see Workspace}): its directory holds
 * the modules `compile` compiles to PHP, for `run` to load, and what Wasmtime
 * and Node.js keep.
 */
final class WorkspaceInput
{
    public static function configure(Command $command): void
    {
        $command->addOption('workspace', null, InputOption::VALUE_REQUIRED, 'the workspace directory: modules compiled to PHP (code/) and the file cache of OPcache (opcache/), Wasmtime and Node.js keep their files there (default: unwasm-<uid> in the system temporary directory, else var/work-<uid> in the package, else memory when neither can be written)');
    }

    /** The workspace, which $logger is told of. */
    public static function read(InputInterface $input, LoggerInterface $logger = new NullLogger()): Workspace
    {
        $directory = $input->getOption('workspace');
        $workspace = new Workspace(is_string($directory) ? $directory : null);
        $logger->info('unwasm: workspace {path}', ['path' => $workspace->path ?? 'in memory (no directory could be written)']);

        return $workspace;
    }
}
