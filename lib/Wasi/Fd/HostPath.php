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

namespace UnWasm\Wasi\Fd;

/**
 * Guest paths and the host paths they map to, on POSIX and Windows hosts.
 *
 * Windows treats `\` as a separator too, takes `C:` and `\` prefixes as
 * absolute, and normalises plain paths: it drops trailing dots and spaces (so
 * `.. ` would be `..`) and maps device names (`NUL`, `COM1`, `con.txt`) to
 * devices in any directory. So there guest paths are split on both separators,
 * and host paths carry the `\\?\` prefix, which turns all of that off: each
 * component is then taken literally, as a file name (and paths may be up to
 * 32,767 characters long instead of 260).
 *
 * @internal
 */
final class HostPath
{
    /**
     * The components of a guest path ("" for repeated and trailing separators).
     *
     * @return list<string>
     */
    public static function split(string $path, bool $windows): array
    {
        return $windows ? (preg_split('~[/\\\\]~', $path) ?: [$path]) : explode('/', $path);
    }

    /**
     * Whether a guest path (or a symlink target) is absolute: it may not be
     * used.
     */
    public static function isAbsolute(string $path, bool $windows): bool
    {
        if (str_starts_with($path, '/')) {
            return true;
        }

        return $windows && (str_starts_with($path, '\\') || 1 === preg_match('/^[A-Za-z]:/', $path));
    }

    /**
     * The host path of components below a host directory. On Windows it is a
     * `\\?\` path, so the components are taken literally.
     *
     * @param string       $root       an absolute host directory, as realpath()
     *                                 gives it
     * @param list<string> $components
     */
    public static function join(string $root, array $components, bool $windows): string
    {
        if (!$windows) {
            return [] === $components ? $root : rtrim($root, '/').'/'.implode('/', $components);
        }
        $root = str_replace('/', '\\', $root);
        if (!str_starts_with($root, '\\\\?\\')) {
            // a UNC root (\\server\share) is \\?\UNC\server\share
            $root = str_starts_with($root, '\\\\') ? '\\\\?\\UNC\\'.substr($root, 2) : '\\\\?\\'.$root;
        }

        return [] === $components ? $root : rtrim($root, '\\').'\\'.implode('\\', $components);
    }
}
