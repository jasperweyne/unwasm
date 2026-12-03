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

use UnWasm\Wasi\Errno;
use UnWasm\Wasi\WasiError;

/**
 * A directory: a preopened one, or one opened below it. Paths are resolved
 * relative to it and may not leave it: the WASI capability model. They are
 * walked component by component (see {@see Walk}), so a symlink cannot lead out
 * either: `..` above the directory, absolute paths and symlinks to absolute
 * paths are refused (EPERM), even when they would end up inside a preopen again.
 *
 * The descriptor does not keep a trusted absolute host path: the guest owns the
 * filesystem and could replace a directory it had opened with a symlink (rename
 * or remove it, then symlink the name elsewhere), which would let a path
 * resolved against a cached absolute path escape the preopen. Instead it keeps
 * the preopen's root (the one path the guest cannot move, as it is not itself
 * below a preopen) and this directory's path below it, and walks from the root
 * on every use.
 */
final class DirectoryDescriptor extends Descriptor
{
    /**
     * @param string  $root     the preopen's host path (absolute, no symlinks):
     *                          the trusted anchor
     * @param string  $relative this directory's path below $root ("" for the
     *                          preopen itself), as walked
     * @param ?string $preopen  the guest name, for a preopened directory
     */
    public function __construct(
        public readonly string $root,
        public readonly string $relative,
        public readonly ?string $preopen,
        int $rightsBase,
        int $rightsInheriting,
    ) {
        parent::__construct(Filetype::DIRECTORY, $rightsBase, $rightsInheriting);
    }

    /**
     * Walks a guest path below this directory and calls $fn with where it led,
     * then restores the working directory. This directory's own path is walked
     * from the preopen root first, so an ancestor the guest replaced with a
     * symlink since it was opened is caught; the guest path is then walked from
     * it, keeping the descriptor's own boundary (`..` may not climb above this
     * directory, as under any directory fd). See Walk for the rules, and
     * Location for what $fn may rely on.
     *
     * @template T
     *
     * @param \Closure(Location): T $fn
     * @param bool                  $enter whether the path must be a directory,
     *                                     which $fn is then in
     *
     * @return T
     *
     * @throws WasiError when the path leaves the directory, or does not resolve
     */
    public function at(string $path, bool $follow, \Closure $fn, bool $enter = false): mixed
    {
        $windows = \PHP_OS_FAMILY === 'Windows';
        if ('' === $path) {
            throw new WasiError(Errno::NOENT);
        }
        if (HostPath::isAbsolute($path, $windows)) {
            throw new WasiError(Errno::PERM);
        }
        // pinned to the working directory where it can be restored; Windows
        // paths are absolute \\?\ paths (see HostPath)
        $cwd = $windows || !function_exists('chdir') ? false : getcwd();
        try {
            $walk = new Walk($this->root, false !== $cwd, $windows);
            if ('' !== $this->relative) {
                $walk->walk($this->relative, true, true);
            }

            return $fn($walk->walk($path, $follow, $enter));
        } finally {
            if (false !== $cwd) {
                @chdir($cwd);
            }
        }
    }
}
