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

namespace UnWasm\Compiler\Build;

use UnWasm\Workspace;

/**
 * The version of a compiler build, as `unwasm version` prints it (the release
 * and the id of the source), which CompilerBuild::version() gives: builds of
 * the same source produce the same output, whichever way they run, so it keys
 * what they compiled. Each build is asked once, and its answer kept in the
 * values of the workspace, by the build's path, size and modification time (a
 * rebuild changes them, without the file being read).
 *
 * @internal
 */
final class BuildVersion
{
    /** @var array<string, string> by file */
    private static array $versions = [];

    /**
     * @param string $file the file of $build: the binary, module or PHP file it runs
     */
    public static function of(CompilerBuild $build, string $file, Workspace $workspace): string
    {
        clearstatcache(true, $file);
        $key = hash('xxh128', $file.':'.filesize($file).':'.filemtime($file));

        return self::$versions[$key] ??= $workspace->value("compiler.$key", static fn (): string => trim($build->run(['version'], '')));
    }
}
