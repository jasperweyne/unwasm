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
use UnWasm\Wasi\HostFs;
use UnWasm\Wasi\WasiError;

/**
 * Where a guest path led (see {@see DirectoryDescriptor::at()}): an entry,
 * which need not exist, in a directory below a preopen's root, or a directory
 * itself. It is only valid within the at() call that made it.
 *
 * While pinned, the process's working directory is that directory (see Walk),
 * so target() is a relative name, which a guest cannot redirect by replacing a
 * component of the path with a symlink (from another instance working on the
 * same directory, say). PHP opens files and creates symlinks by absolute path
 * only (it expands a relative one against the working directory's path), so
 * open() verifies that it opened the entry, and create() and stage() put new
 * entries in the preopen's root, which the guest cannot move, before moving
 * them in.
 *
 * @internal
 */
final class Location
{
    /**
     * @param string       $root   the preopen's host directory
     * @param list<string> $dir    the directory's components below $root
     * @param ?string      $name   the entry, or null for the directory itself
     * @param bool         $slash  whether the guest path ended in a separator
     * @param bool         $pinned whether the working directory is the
     *                             directory
     */
    public function __construct(
        public readonly string $root,
        public readonly array $dir,
        public readonly ?string $name,
        public readonly bool $slash,
        private readonly bool $pinned,
        private readonly bool $windows,
    ) {
    }

    /**
     * The path to give PHP's filesystem functions for the entry: when pinned,
     * the name with ./ (a bare name may be a stream wrapper, such as data:,x).
     */
    public function target(): string
    {
        return $this->pinned ? './'.($this->name ?? '') : $this->absolute();
    }

    /** The entry's absolute host path. */
    public function absolute(): string
    {
        return HostPath::join($this->root, $this->components(), $this->windows);
    }

    /** The entry's path below the root ("" for the root). */
    public function relative(): string
    {
        return implode('/', $this->components());
    }

    /**
     * The path to give PHP's filesystem functions for an entry of the entry (a
     * directory).
     */
    public function child(string $name): string
    {
        return $this->pinned && null === $this->name ? "./$name" : HostPath::join($this->root, [...$this->components(), $name], $this->windows);
    }

    /**
     * The entry's lstat(), or null when there is nothing there.
     *
     * @return ?array<int|string, int>
     */
    public function stat(): ?array
    {
        $target = $this->target();
        clearstatcache(true, $target);
        $stat = @lstat($target);

        return false === $stat ? null : $stat;
    }

    /**
     * Opens the existing entry. PHP opens by absolute path (when pinned, the
     * working directory's path as the kernel reports it, then the name), which
     * the guest could redirect in between, so the stream must be the file the
     * entry still is (an outside file cannot have the entry's identity).
     *
     * @return resource
     */
    public function open(string $mode): mixed
    {
        $target = $this->target();
        $stream = HostFs::call(static fn () => fopen($target, $mode), Errno::ACCES);
        $opened = HostFs::call(static fn () => fstat($stream));
        $here = $this->stat();
        if (null === $here || !HostFs::sameFile($opened, $here)) {
            fclose($stream);

            throw new WasiError(Errno::NOENT);
        }

        return $stream;
    }

    /**
     * Creates the entry as a new, empty file (mode 0600), open for reading and
     * writing: made in the root, then moved in.
     *
     * @return resource
     */
    public function create(): mixed
    {
        $stage = $this->stage();
        $stream = HostFs::call(static fn () => fopen($stage, 'x+'), Errno::ACCES);
        @chmod($stage, 0o600);
        try {
            $this->moveIn($stage);
        } catch (WasiError $e) {
            fclose($stream);

            throw $e;
        }

        return $stream;
    }

    /**
     * Moves a staged entry (see {@see self::stage()}) in as the entry, which
     * must not exist (a dangling symlink included); the staged entry is removed
     * either way.
     */
    public function moveIn(string $stage): void
    {
        if (null !== $this->stat() || !@rename($stage, $this->target())) {
            $exists = null !== $this->stat();
            @unlink($stage);

            throw new WasiError($exists ? Errno::EXIST : Errno::ACCES);
        }
    }

    /**
     * A new host path in the root, for an entry to be moved in: the root is not
     * below a preopen, so the guest cannot redirect it, and the name is not one
     * it can guess.
     */
    public function stage(): string
    {
        return HostPath::join($this->root, ['.unwasm-'.bin2hex(random_bytes(8))], $this->windows);
    }

    /** @return list<string> */
    private function components(): array
    {
        return null === $this->name ? $this->dir : [...$this->dir, $this->name];
    }
}
