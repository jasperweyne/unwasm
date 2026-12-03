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

namespace UnWasm\Runtime;

use UnWasm\Runtime\Exception\LinkException;

/**
 * A module implemented in PHP that needs the instances importing from it, such
 * as WASI, which works on its importer's exported memory. Registered in a
 * Linker like any instance.
 */
interface HostModule extends Instance
{
    /**
     * Called by the Linker once it has constructed an instance that imports
     * from this module, before the instance's start function runs.
     *
     * @throws LinkException when this module cannot serve the instance
     */
    public function linked(Instance $importer): void;
}
