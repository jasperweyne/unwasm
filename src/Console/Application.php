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

use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** The unwasm command line, from PHP (bin/unwasm). */
final class Application extends ConsoleApplication
{
    public function __construct()
    {
        parent::__construct('unwasm');
        $this->addCommands([
            new RunCommand(),
            new CompileCommand(),
        ]);
    }

    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        $input ??= new CommandLineInput();
        $name = $input->getFirstArgument();
        if ($input instanceof CommandLineInput && null !== $name && $this->has($name)) {
            $command = $this->get($name);
            $command->mergeApplicationDefinition();
            $input->endOptionsAtModule($command->getDefinition());
        }

        return parent::run($input, $output);
    }
}
