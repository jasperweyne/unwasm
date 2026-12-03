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

use Symfony\Component\Console\Input\ArgvInput;

/**
 * The process's command line, where options end at a command's `module`
 * argument: what follows is the module's own command line, options included
 * (`unwasm run app.wasm --verbose`), as in Wasmtime.
 */
final class CommandLineInput extends ArgvInput
{
    protected function parseToken(string $token, bool $parseOptions): bool
    {
        return parent::parseToken($token, $parseOptions) && !isset($this->arguments['module']);
    }
}
