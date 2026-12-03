<?php

/*
 * Copyright 2021-2026 Jasper Weyne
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

namespace UnWasm\Runtime;

use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Extern\GlobalVar;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Extern\Table;
use UnWasm\Runtime\Extern\Tag;

/**
 * A module instance as other modules see it: its exports. Compiled modules and
 * host modules implemented in PHP (see {@see HostModule}) both are, so a Linker
 * imports from either the same way.
 */
interface Instance
{
    public function export(string $name): FuncRef|Memory|Table|GlobalVar|Tag|null;
}
