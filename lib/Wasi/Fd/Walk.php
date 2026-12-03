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
 * Walks guest paths below a preopen's root one component at a time (see
 * DirectoryDescriptor::at()): no `..` above the floor, no absolute paths, and
 * symlinks followed by reading them and walking their targets under the same
 * rules (at most 32 per walk), so a symlink cannot lead out either.
 *
 * Pinned, it enters each directory with chdir() and checks that it is the one
 * lstat() looked at, so the kernel holds the directory it reached (see Location).
 * Unpinned (on Windows, or where the working directory cannot be restored),
 * each step names the full host path. Thread-safe (ZTS) builds of PHP
 * virtualize the working directory, which weakens pinning to the same checks,
 * made by path.
 *
 * @internal
 */
final class Walk
{
    /** Symlinks followed in one walk. */
    private const MAX_SYMLINKS = 32;

    /** @var list<string> the components entered, below the root */
    private array $stack = [];

    /**
     * @var list<array<int|string, int>> the stat() of the root and each entered
     *                                   directory
     */
    private array $ids = [];

    private int $links = 0;

    /** Starts at the root (entering it, when pinned). */
    public function __construct(
        private readonly string $root,
        private readonly bool $pinned,
        private readonly bool $windows,
    ) {
        if ($pinned && !@chdir($root)) {
            throw new WasiError(Errno::ACCES);
        }
        $this->ids[] = HostFs::call(static fn () => @stat($pinned ? '.' : $root), Errno::NOENT);
    }

    /**
     * Walks a guest path from where the walk is, and returns where it led.
     * Every component but the last is entered (the last as well when $enter);
     * symlinks are followed, the last one only when $follow, $enter, or the
     * path ends in a separator. `..` may not climb above where this walk
     * started. Missing components are ENOENT and non-directories ENOTDIR,
     * except for a last one that is not entered, which need not exist.
     *
     * A path that ends on a directory without $enter leads to that directory as
     * an entry of its parent, so operations on it work by name too (the root
     * has no parent: it stays the directory).
     */
    public function walk(string $path, bool $follow, bool $enter = false): Location
    {
        $floor = count($this->stack);
        $slash = str_ends_with($path, '/') || ($this->windows && str_ends_with($path, '\\'));
        $name = null;
        // a stack, in reverse, so taking the next component is O(1)
        $queue = array_reverse(HostPath::split($path, $this->windows));
        while ([] !== $queue) {
            $component = array_pop($queue);
            $last = [] === $queue || $queue === [''];
            if ('' === $component || '.' === $component) {
                continue;
            }
            if ('..' === $component) {
                if (count($this->stack) <= $floor) {
                    throw new WasiError(Errno::PERM);
                }
                $this->up();
                continue;
            }
            // (./: a bare name may be a stream wrapper, such as data:,x)
            $entry = $this->pinned ? "./$component" : HostPath::join($this->root, [...$this->stack, $component], $this->windows);
            clearstatcache(true, $entry);
            $stat = @lstat($entry);
            if (false !== $stat && Filetype::SYMBOLIC_LINK === Filetype::ofMode($stat['mode']) && (!$last || $follow || $slash || $enter)) {
                if (++$this->links > self::MAX_SYMLINKS) {
                    throw new WasiError(Errno::LOOP);
                }
                $target = @readlink($entry);
                if (!is_string($target) || HostPath::isAbsolute($target, $this->windows)) {
                    throw new WasiError(Errno::PERM);
                }
                foreach (array_reverse(HostPath::split($target, $this->windows)) as $next) {
                    $queue[] = $next;
                }
                continue;
            }
            if ($last && !$enter) {
                $name = $component;
                break;
            }
            if (false === $stat) {
                throw new WasiError(Errno::NOENT);
            }
            if (Filetype::DIRECTORY !== Filetype::ofMode($stat['mode'])) {
                throw new WasiError(Errno::NOTDIR);
            }
            $this->enter($component, $stat);
        }
        if (null === $name && !$enter && [] !== $this->stack) {
            $name = $this->stack[count($this->stack) - 1];
            $this->up();
        }

        return new Location($this->root, $this->stack, $name, $slash, $this->pinned, $this->windows);
    }

    /**
     * Enters a directory, which must be the one lstat() saw: one the guest
     * replaced with a symlink in between is ENOENT.
     *
     * @param array<int|string, int> $stat
     */
    private function enter(string $component, array $stat): void
    {
        if ($this->pinned) {
            if (!@chdir($component)) {
                throw new WasiError(Errno::ACCES);
            }
            clearstatcache();
            $here = @stat('.');
            if (false === $here || !HostFs::sameFile($here, $stat)) {
                throw new WasiError(Errno::NOENT);
            }
        }
        $this->stack[] = $component;
        $this->ids[] = $stat;
    }

    /**
     * Leaves the directory entered for its parent, which must still be the one
     * entered before.
     */
    private function up(): void
    {
        array_pop($this->stack);
        array_pop($this->ids);
        if ($this->pinned) {
            clearstatcache();
            $parent = @chdir('..') ? @stat('.') : false;
            if (false === $parent || !HostFs::sameFile($parent, $this->ids[count($this->ids) - 1])) {
                throw new WasiError(Errno::NOENT);
            }
        }
    }
}
