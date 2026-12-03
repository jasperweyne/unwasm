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

namespace UnWasm\Tests;

use UnWasm\Workspace;

/**
 * The workspace of the tests, with its directory in var/: one per user, as a
 * directory another user owns is refused.
 */
final class TestWorkspace
{
    private static ?Workspace $instance = null;

    public static function get(): Workspace
    {
        return self::$instance ??= new Workspace(dirname(__DIR__).'/var/work-'.(function_exists('posix_geteuid') ? posix_geteuid() : 'user'));
    }
}
