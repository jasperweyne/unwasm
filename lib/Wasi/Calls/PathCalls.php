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

namespace UnWasm\Wasi\Calls;

use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Math\Target32\I64;
use UnWasm\Wasi\Abi;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Descriptors;
use UnWasm\Wasi\Fd\DirectoryDescriptor;
use UnWasm\Wasi\Fd\Filetype;
use UnWasm\Wasi\Fd\HostPath;
use UnWasm\Wasi\Fd\Location;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\Fd\StreamDescriptor;
use UnWasm\Wasi\HostFs;
use UnWasm\Wasi\WasiError;

/**
 * WASI functions on paths below a directory descriptor (`path_*`). Paths are
 * walked by the DirectoryDescriptor, which keeps them inside it, and each
 * function works on the Location the walk led to: by name, in the directory the
 * walk holds (see {@see Location}). Each needs its right on the descriptor
 * (ENOTCAPABLE).
 *
 * @internal
 */
final class PathCalls
{
    use Abi;

    private const LOOKUP_SYMLINK_FOLLOW = 1;

    private const OFLAGS_CREAT = (1 << 0);
    private const OFLAGS_DIRECTORY = (1 << 1);
    private const OFLAGS_EXCL = (1 << 2);
    private const OFLAGS_TRUNC = (1 << 3);

    public function __construct(
        private readonly Memory $memory,
        private readonly Descriptors $fds,
    ) {
    }

    /**
     * Walks a path argument below a directory descriptor, which needs $rights,
     * and calls $fn with where it led (see {@see DirectoryDescriptor::at()}).
     *
     * @template T
     *
     * @param \Closure(Location): T $fn
     *
     * @return T
     */
    private function at(int $fd, int $rights, int $ptr, int $length, bool $follow, \Closure $fn): mixed
    {
        return $this->fds->dir($fd, $rights)->at($this->path($ptr, $length), $follow, $fn);
    }

    #[Syscall('path_create_directory', 'iii:i')]
    public function pathCreateDirectory(int $fd, int $ptr, int $length): void
    {
        $this->at($fd, Rights::PATH_CREATE_DIRECTORY, $ptr, $length, false, static function (Location $at): void {
            $target = $at->target();
            if (null !== $at->stat()) {
                throw new WasiError($at->slash && !is_dir($target) ? Errno::NOTDIR : Errno::EXIST);
            }
            HostFs::call(static fn () => mkdir($target, 0o700), Errno::NOENT);
        });
    }

    #[Syscall('path_filestat_get', 'iiiii:i')]
    public function pathFilestatGet(int $fd, int $flags, int $ptr, int $length, int $buf): void
    {
        $follow = (bool) ($flags & self::LOOKUP_SYMLINK_FOLLOW);
        $stat = $this->at($fd, Rights::PATH_FILESTAT_GET, $ptr, $length, $follow, static function (Location $at) use ($follow): array {
            $target = $at->target();
            clearstatcache(true, $target);
            $stat = HostFs::call(static fn () => $follow || $at->slash ? stat($target) : lstat($target), Errno::NOENT);
            if ($at->slash && Filetype::DIRECTORY !== Filetype::ofMode($stat['mode'])) {
                throw new WasiError(Errno::NOTDIR);
            }

            return $stat;
        });
        $this->memory->store($buf, HostFs::filestat($stat));
    }

    #[Syscall('path_filestat_set_times', 'iiiiIIi:i')]
    public function pathFilestatSetTimes(int $fd, int $flags, int $ptr, int $length, int|I64 $atim, int|I64 $mtim, int $fstFlags): void
    {
        $follow = (bool) ($flags & self::LOOKUP_SYMLINK_FOLLOW);
        $this->at($fd, Rights::PATH_FILESTAT_SET_TIMES, $ptr, $length, $follow, static function (Location $at) use ($follow, $atim, $mtim, $fstFlags): void {
            $stat = $at->stat() ?? throw new WasiError(Errno::NOENT);
            if (!$follow && Filetype::SYMBOLIC_LINK === Filetype::ofMode($stat['mode'])) {
                // PHP can only set the times of a symlink's target
                throw new WasiError(Errno::NOTSUP);
            }
            HostFs::setTimes($at->target(), $atim, $mtim, $fstFlags);
        });
    }

    /**
     * A hard link. Its two paths may be in different directories, which one
     * walk cannot hold at once: the source is linked into the root first (see
     * {@see Location::stage()}), then moved in as the new entry.
     */
    #[Syscall('path_link', 'iiiiiii:i')]
    public function pathLink(int $oldFd, int $oldFlags, int $oldPtr, int $oldLength, int $newFd, int $newPtr, int $newLength): void
    {
        $follow = (bool) ($oldFlags & self::LOOKUP_SYMLINK_FOLLOW);
        $old = $this->at($oldFd, Rights::PATH_LINK_SOURCE, $oldPtr, $oldLength, $follow, static fn (Location $at): array => [$at->stat(), $at->slash]);
        [$newExists, $newSlash] = $this->at($newFd, Rights::PATH_LINK_TARGET, $newPtr, $newLength, false, static fn (Location $at): array => [null !== $at->stat(), $at->slash]);
        [$stat, $oldSlash] = $old;
        if (null === $stat) {
            throw new WasiError(Errno::NOENT);
        }
        if ($newExists) {
            throw new WasiError(Errno::EXIST);
        }
        // a hard link to a symlink would make its relative target relative to
        // another directory: one that may lead out
        if (in_array(Filetype::ofMode($stat['mode']), [Filetype::DIRECTORY, Filetype::SYMBOLIC_LINK], true)) {
            throw new WasiError(Errno::PERM);
        }
        if ($oldSlash || $newSlash) {
            throw new WasiError(Errno::NOENT);
        }
        $stage = $this->at($oldFd, Rights::PATH_LINK_SOURCE, $oldPtr, $oldLength, $follow, static function (Location $at) use ($stat): string {
            $target = $at->target();
            $stage = $at->stage();
            HostFs::call(static fn () => link($target, $stage), Errno::NOENT);
            clearstatcache(true, $stage);
            $staged = @lstat($stage);
            if (false === $staged || !HostFs::sameFile($staged, $stat)) {
                @unlink($stage);

                throw new WasiError(Errno::NOENT);
            }

            return $stage;
        });
        try {
            $this->at($newFd, Rights::PATH_LINK_TARGET, $newPtr, $newLength, false, static fn (Location $at) => $at->moveIn($stage));
        } finally {
            @unlink($stage);
        }
    }

    #[Syscall('path_open', 'iiiiiIIii:i')]
    public function pathOpen(int $fd, int $dirflags, int $ptr, int $length, int $oflags, int|I64 $base, int|I64 $inheriting, int $fdflags, int $fdPtr): void
    {
        $needed = Rights::PATH_OPEN
            | (0 !== ($oflags & self::OFLAGS_CREAT) ? Rights::PATH_CREATE_FILE : 0)
            | (0 !== ($oflags & self::OFLAGS_TRUNC) ? Rights::PATH_FILESTAT_SET_SIZE : 0);
        $dir = $this->fds->dir($fd, $needed);
        $follow = (bool) ($dirflags & self::LOOKUP_SYMLINK_FOLLOW);
        [$base, $inheriting] = [Rights::of($base) & $dir->rightsInheriting, Rights::of($inheriting) & $dir->rightsInheriting];
        $new = $dir->at($this->path($ptr, $length), $follow, static function (Location $at) use ($dir, $oflags, $follow, $base, $inheriting, $fdflags): DirectoryDescriptor|StreamDescriptor {
            $create = (bool) ($oflags & self::OFLAGS_CREAT);
            $wantDir = 0 !== ($oflags & self::OFLAGS_DIRECTORY) || $at->slash;
            $write = 0 !== ($base & (Rights::FD_WRITE | Rights::FD_ALLOCATE | Rights::FD_FILESTAT_SET_SIZE)) || 0 !== ($oflags & self::OFLAGS_TRUNC);
            $target = $at->target();
            $stat = $at->stat();
            $type = null !== $stat ? Filetype::ofMode($stat['mode']) : null;

            if (Filetype::SYMBOLIC_LINK === $type && !$follow) {
                throw new WasiError($wantDir ? Errno::NOTDIR : Errno::LOOP);
            }
            if (null !== $stat && $create && 0 !== ($oflags & self::OFLAGS_EXCL)) {
                throw new WasiError(Errno::EXIST);
            }
            if (null === $stat && (!$create || $wantDir)) {
                throw new WasiError(Errno::NOENT);
            }
            if (Filetype::DIRECTORY === $type) {
                if ($create || $write) {
                    throw new WasiError(Errno::ISDIR);
                }

                return new DirectoryDescriptor($dir->root, $at->relative(), null, $base & Rights::DIRECTORY, $inheriting);
            }
            if ($wantDir) {
                throw new WasiError(Errno::NOTDIR);
            }
            if (null !== $stat && (!is_readable($target) || ($write && !is_writable($target)))) {
                throw new WasiError(Errno::ACCES);
            }
            // rights are checked by the descriptor; the mode only has to allow them
            $stream = null === $stat ? $at->create() : $at->open($write ? 'r+' : 'r');
            if (0 !== ($oflags & self::OFLAGS_TRUNC)) {
                HostFs::call(static fn () => ftruncate($stream, 0));
            }
            $opened = HostFs::call(static fn () => fstat($stream));

            return new StreamDescriptor($stream, $dir->root, $at->relative(), Filetype::ofMode($opened['mode']), $base & Rights::FILE, $inheriting, $fdflags & FdCalls::FDFLAGS_ALL, owned: true);
        });
        try {
            $number = $this->fds->add($new);
        } catch (WasiError $e) {
            $new instanceof StreamDescriptor && fclose($new->stream);

            throw $e;
        }
        $this->memory->store($fdPtr, pack('V', $number));
    }

    #[Syscall('path_readlink', 'iiiiii:i')]
    public function pathReadlink(int $fd, int $ptr, int $length, int $buf, int $bufLength, int $usedPtr): void
    {
        $target = $this->at($fd, Rights::PATH_READLINK, $ptr, $length, false, static function (Location $at): string {
            $stat = $at->stat() ?? throw new WasiError(Errno::NOENT);
            if (Filetype::SYMBOLIC_LINK !== Filetype::ofMode($stat['mode'])) {
                throw new WasiError(Errno::INVAL);
            }

            return HostFs::call(static fn () => readlink($at->target()));
        });
        $target = substr($target, 0, $bufLength);
        $this->memory->store($buf, $target);
        $this->memory->store($usedPtr, pack('V', strlen($target)));
    }

    #[Syscall('path_remove_directory', 'iii:i')]
    public function pathRemoveDirectory(int $fd, int $ptr, int $length): void
    {
        $dir = $this->fds->dir($fd, Rights::PATH_REMOVE_DIRECTORY);
        $dir->at($this->path($ptr, $length), false, static function (Location $at) use ($dir): void {
            $stat = $at->stat() ?? throw new WasiError(Errno::NOENT);
            if (Filetype::DIRECTORY !== Filetype::ofMode($stat['mode'])) {
                throw new WasiError(Errno::NOTDIR);
            }
            if ('' === $at->relative() || $at->relative() === $dir->relative) {
                throw new WasiError(Errno::BUSY);
            }
            $target = $at->target();
            if (count(HostFs::call(static fn () => scandir($target))) > 2) {
                throw new WasiError(Errno::NOTEMPTY);
            }
            HostFs::call(static fn () => rmdir($target), Errno::ACCES);
        });
    }

    /**
     * Renames an entry. Within one directory, that is one rename(); between two,
     * which one walk cannot hold at once, the entry is moved into the root
     * first (see {@see Location::stage()}), then on (or back, when that fails).
     */
    #[Syscall('path_rename', 'iiiiii:i')]
    public function pathRename(int $fd, int $oldPtr, int $oldLength, int $newFd, int $newPtr, int $newLength): void
    {
        $facts = static function (Location $at): array {
            $target = $at->target();
            $stat = $at->stat();
            $full = null !== $stat && Filetype::DIRECTORY === Filetype::ofMode($stat['mode']) && count(HostFs::call(static fn () => scandir($target))) > 2;

            return [$stat, $at->slash, [$at->root, ...$at->dir], $at->name, $at->root."\0".$at->relative(), '' === $at->relative(), $full];
        };
        [$old, $oldSlash, $oldDir, , $oldRelative, $oldRoot] = $this->at($fd, Rights::PATH_RENAME_SOURCE, $oldPtr, $oldLength, false, $facts);
        [$new, $newSlash, $newDir, $newName, $newRelative, $newRoot, $newFull] = $this->at($newFd, Rights::PATH_RENAME_TARGET, $newPtr, $newLength, false, $facts);
        if (null === $old) {
            throw new WasiError(Errno::NOENT);
        }
        if ($oldRoot || $newRoot) {
            throw new WasiError(Errno::BUSY);
        }
        $oldIsDir = Filetype::DIRECTORY === Filetype::ofMode($old['mode']);
        if (($oldSlash || $newSlash) && !$oldIsDir) {
            throw new WasiError(Errno::NOTDIR);
        }
        if (null !== $new) {
            $newIsDir = Filetype::DIRECTORY === Filetype::ofMode($new['mode']);
            if ($oldIsDir && !$newIsDir) {
                throw new WasiError(Errno::NOTDIR);
            }
            if (!$oldIsDir && $newIsDir) {
                throw new WasiError(Errno::ISDIR);
            }
            if ($newFull && $oldRelative !== $newRelative) {
                throw new WasiError(Errno::NOTEMPTY);
            }
        }
        // (the paths start with their roots: they compare as host paths)
        if ($oldRelative === $newRelative) {
            return;
        }
        if ($oldIsDir && str_starts_with($newRelative.'/', $oldRelative.'/')) {
            throw new WasiError(Errno::INVAL);
        }
        $rename = static function (Location $at, string $to) use ($old): void {
            $stat = $at->stat();
            if (null === $stat || !HostFs::sameFile($stat, $old)) {
                throw new WasiError(Errno::NOENT);
            }
            $from = $at->target();
            HostFs::call(static fn () => rename($from, $to), Errno::ACCES);
        };
        if ($oldDir === $newDir) {
            assert(null !== $newName);
            $this->at($fd, Rights::PATH_RENAME_SOURCE, $oldPtr, $oldLength, false, static fn (Location $at) => $rename($at, $newName));

            return;
        }
        $stage = $this->at($fd, Rights::PATH_RENAME_SOURCE, $oldPtr, $oldLength, false, static function (Location $at) use ($rename): string {
            $stage = $at->stage();
            $rename($at, $stage);

            return $stage;
        });
        try {
            $this->at($newFd, Rights::PATH_RENAME_TARGET, $newPtr, $newLength, false, static function (Location $at) use ($stage): void {
                $target = $at->target();
                HostFs::call(static fn () => rename($stage, $target), Errno::ACCES);
            });
        } catch (WasiError $e) {
            // put it back where it was
            $this->at($fd, Rights::PATH_RENAME_SOURCE, $oldPtr, $oldLength, false, static fn (Location $at) => @rename($stage, $at->target()));

            throw $e;
        }
    }

    #[Syscall('path_symlink', 'iiiii:i')]
    public function pathSymlink(int $oldPtr, int $oldLength, int $fd, int $newPtr, int $newLength): void
    {
        $target = $this->path($oldPtr, $oldLength);
        $windows = \PHP_OS_FAMILY === 'Windows';
        $this->at($fd, Rights::PATH_SYMLINK, $newPtr, $newLength, false, static function (Location $at) use ($target, $windows): void {
            if ('' === $target || HostPath::isAbsolute($target, $windows)) {
                throw new WasiError('' === $target ? Errno::NOENT : Errno::PERM);
            }
            if (null !== $at->stat()) {
                throw new WasiError(Errno::EXIST);
            }
            if ($at->slash) {
                throw new WasiError(Errno::NOENT);
            }
            // a target that climbs above the root is refused: the guest could
            // not follow it, but the host (or an engine that is not a sandbox)
            // could
            $depth = count($at->dir);
            foreach (HostPath::split($target, $windows) as $component) {
                $depth += match ($component) {
                    '', '.' => 0,
                    '..' => -1,
                    default => 1,
                };
                if ($depth < 0) {
                    throw new WasiError(Errno::PERM);
                }
            }
            $stage = $at->stage();
            HostFs::call(static fn () => symlink($target, $stage), Errno::NOENT);
            $at->moveIn($stage);
        });
    }

    #[Syscall('path_unlink_file', 'iii:i')]
    public function pathUnlinkFile(int $fd, int $ptr, int $length): void
    {
        $this->at($fd, Rights::PATH_UNLINK_FILE, $ptr, $length, false, static function (Location $at): void {
            $stat = $at->stat() ?? throw new WasiError(Errno::NOENT);
            if (Filetype::DIRECTORY === Filetype::ofMode($stat['mode'])) {
                throw new WasiError(Errno::ISDIR);
            }
            if ($at->slash) {
                throw new WasiError(Errno::NOTDIR);
            }
            $target = $at->target();
            HostFs::call(static fn () => unlink($target), Errno::ACCES);
        });
    }

    /**
     * A path argument (EILSEQ when it is not UTF-8, EINVAL when it holds a NUL,
     * ENOMEM when copying it would pass memory_limit).
     */
    private function path(int $ptr, int $length): string
    {
        $path = self::guestBytes($this->memory, $ptr, $length);
        if (1 !== preg_match('//u', $path)) {
            throw new WasiError(Errno::ILSEQ);
        }
        if (str_contains($path, "\0")) {
            throw new WasiError(Errno::INVAL);
        }

        return $path;
    }
}
