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

namespace UnWasm\Compiler;

use UnWasm\Workspace;

/**
 * The source id of a compiler build (`unwasm version`), which Compiler::id()
 * gives: builds of the same source produce the same output, whichever way they
 * run, so it keys what they compiled. Each build is asked once, and its answer
 * kept in the values of the workspace, by the build's path, size and
 * modification time (a rebuild changes them, without the file being read).
 *
 * @internal
 */
final class SourceId
{
    /** @var array<string, string> by build */
    private static array $ids = [];

    /**
     * @param string $file the build: the binary, module or PHP file the
     *                     compiler runs
     */
    public static function of(Compiler $compiler, string $file, Workspace $workspace): string
    {
        clearstatcache(true, $file);
        $build = hash('xxh128', $file.':'.filesize($file).':'.filemtime($file));

        return self::$ids[$build] ??= $workspace->value("compiler.$build", static fn (): string => trim($compiler->run(['version'], '')));
    }
}
