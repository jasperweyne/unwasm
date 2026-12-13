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

use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;

/**
 * The process's command line, where options end at a command's `module`
 * argument: what follows is the module's own command line, options included
 * (`unwasm run app.wasm --verbose`), as in Wasmtime. That holds for the
 * application's options too (-v, -q, -h, -V, ...) once the command is known
 * (see {@see self::endOptionsAtModule()}).
 */
final class CommandLineInput extends ArgvInput
{
    /** The tokens parsed after the module: its command line. */
    private int $moduleTokens = 0;

    /** The command line up to the module, once known: unwasm's own. */
    private ?ArgvInput $own = null;

    /**
     * Reads the application's options only from before the module, which the
     * application reads before it parses the command line for the command (with
     * $definition, the command's, the application's merged in).
     */
    public function endOptionsAtModule(InputDefinition $definition): void
    {
        $tokens = $this->getRawTokens();
        $probe = new self(['unwasm', ...$tokens]);
        try {
            $probe->bind($definition);
        } catch (ExceptionInterface) {
            return; // the command reports it when it binds
        }
        $this->own = new ArgvInput(['unwasm', ...array_slice($tokens, 0, count($tokens) - $probe->moduleTokens)]);
    }

    /** @param string|array<mixed> $values */
    public function hasParameterOption(string|array $values, bool $onlyParams = false): bool
    {
        return null !== $this->own ? $this->own->hasParameterOption($values, $onlyParams) : parent::hasParameterOption($values, $onlyParams);
    }

    /**
     * @param string|array<mixed>                     $values
     * @param string|bool|int|float|array<mixed>|null $default
     */
    public function getParameterOption(string|array $values, string|bool|int|float|array|null $default = false, bool $onlyParams = false): mixed
    {
        return null !== $this->own ? $this->own->getParameterOption($values, $default, $onlyParams) : parent::getParameterOption($values, $default, $onlyParams);
    }

    protected function parseToken(string $token, bool $parseOptions): bool
    {
        if (isset($this->arguments['module'])) {
            ++$this->moduleTokens;
        }

        return parent::parseToken($token, $parseOptions) && !isset($this->arguments['module']);
    }
}
