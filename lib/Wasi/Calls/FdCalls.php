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
use UnWasm\Wasi\Fd\Location;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\Fd\StreamDescriptor;
use UnWasm\Wasi\HostFs;
use UnWasm\Wasi\WasiError;

/**
 * WASI functions on open descriptors (`fd_*`). Reads and writes go through
 * Buffers.
 *
 * @internal
 */
final class FdCalls
{
    use Abi;
    use Buffers;

    public const FDFLAGS_APPEND = (1 << 0);
    public const FDFLAGS_DSYNC = (1 << 1);
    public const FDFLAGS_NONBLOCK = (1 << 2);
    public const FDFLAGS_RSYNC = (1 << 3);
    public const FDFLAGS_SYNC = (1 << 4);
    public const FDFLAGS_ALL = self::FDFLAGS_APPEND | self::FDFLAGS_DSYNC | self::FDFLAGS_NONBLOCK | self::FDFLAGS_RSYNC | self::FDFLAGS_SYNC;

    /**
     * @param ?int $fileSize the size a guest may grow a file to (EFBIG), null
     *                       for no limit
     */
    public function __construct(
        private readonly Memory $memory,
        private readonly Descriptors $fds,
        private readonly ?int $fileSize = null,
    ) {
    }

    #[Syscall('fd_advise', 'iIIi:i')]
    public function fdAdvise(int $fd, int|I64 $offset, int|I64 $length, int $advice): void
    {
        $this->fds->stream($fd);
        if ($advice < 0 || $advice > 5) {
            throw new WasiError(Errno::INVAL);
        }
    }

    #[Syscall('fd_allocate', 'iII:i')]
    public function fdAllocate(int $fd, int|I64 $offset, int|I64 $length): void
    {
        $desc = $this->fds->stream($fd, Rights::FD_ALLOCATE);
        [$offset, $length] = [self::int($offset), self::int($length)];
        $end = $offset + $length;
        if ($end < 0 || $offset < 0 || $length <= 0) {
            throw new WasiError(Errno::INVAL);
        }
        $stat = HostFs::call(static fn () => fstat($desc->stream));
        if ($end > $stat['size']) {
            $this->checkSize($desc, $end);
            HostFs::call(static fn () => ftruncate($desc->stream, $end), Errno::NOSPC);
        }
    }

    #[Syscall('fd_close', 'i:i')]
    public function fdClose(int $fd): void
    {
        $this->fds->close($fd);
    }

    #[Syscall('fd_datasync', 'i:i')]
    public function fdDatasync(int $fd): void
    {
        $this->fdSync($fd);
    }

    #[Syscall('fd_sync', 'i:i')]
    public function fdSync(int $fd): void
    {
        $desc = $this->fds->get($fd);
        if ($desc instanceof StreamDescriptor) {
            fflush($desc->stream);
        }
    }

    #[Syscall('fd_fdstat_get', 'ii:i')]
    public function fdFdstatGet(int $fd, int $ptr): void
    {
        $desc = $this->fds->get($fd);
        $this->memory->store($ptr, pack('CxvV', $desc->filetype->value, $desc->flags, 0)
            .self::packU64($desc->rightsBase).self::packU64($desc->rightsInheriting));
    }

    #[Syscall('fd_fdstat_set_flags', 'ii:i')]
    public function fdFdstatSetFlags(int $fd, int $flags): void
    {
        $desc = $this->fds->get($fd);
        if (0 !== ($flags & ~self::FDFLAGS_ALL)) {
            throw new WasiError(Errno::INVAL);
        }
        if ($desc instanceof DirectoryDescriptor) {
            throw new WasiError(Errno::BADF);
        }
        // kept and reported; only append, and non-blocking on a socket, change
        // what PHP does
        if ($desc instanceof StreamDescriptor && Filetype::SOCKET_STREAM === $desc->filetype) {
            stream_set_blocking($desc->stream, 0 === ($flags & self::FDFLAGS_NONBLOCK));
        }
        $desc->flags = $flags;
    }

    #[Syscall('fd_fdstat_set_rights', 'iII:i')]
    public function fdFdstatSetRights(int $fd, int|I64 $base, int|I64 $inheriting): void
    {
        $desc = $this->fds->get($fd);
        [$base, $inheriting] = [Rights::of($base), Rights::of($inheriting)];
        // rights can only be dropped
        if (($base & ~$desc->rightsBase) !== 0 || ($inheriting & ~$desc->rightsInheriting) !== 0) {
            throw new WasiError(Errno::NOTCAPABLE);
        }
        $desc->rightsBase = $base;
        $desc->rightsInheriting = $inheriting;
    }

    #[Syscall('fd_filestat_get', 'ii:i')]
    public function fdFilestatGet(int $fd, int $ptr): void
    {
        $desc = $this->fds->get($fd);
        if ($desc instanceof DirectoryDescriptor) {
            $stat = $desc->at('.', false, static fn (Location $at): array => $at->stat() ?? throw new WasiError(Errno::NOENT));
            $this->memory->store($ptr, HostFs::filestat($stat));

            return;
        }
        assert($desc instanceof StreamDescriptor);
        $stat = null !== $desc->root ? HostFs::call(static fn () => fstat($desc->stream)) : null;
        $this->memory->store($ptr, null !== $stat
            ? HostFs::filestat($stat, $desc->filetype)
            : str_repeat("\0", 16).pack('Cx7', $desc->filetype->value).str_repeat("\0", 40));
    }

    #[Syscall('fd_filestat_set_size', 'iI:i')]
    public function fdFilestatSetSize(int $fd, int|I64 $size): void
    {
        $desc = $this->fds->stream($fd, Rights::FD_FILESTAT_SET_SIZE);
        $size = self::int($size);
        if ($size < 0) {
            throw new WasiError(Errno::INVAL);
        }
        $this->checkSize($desc, $size);
        HostFs::call(static fn () => ftruncate($desc->stream, $size), Errno::FBIG);
    }

    #[Syscall('fd_filestat_set_times', 'iIIi:i')]
    public function fdFilestatSetTimes(int $fd, int|I64 $atim, int|I64 $mtim, int $flags): void
    {
        $desc = $this->fds->get($fd);
        if ($desc instanceof StreamDescriptor && null === $desc->root) {
            throw new WasiError(Errno::BADF);
        }
        if (0 === ($desc->rightsBase & Rights::FD_FILESTAT_SET_TIMES)) {
            throw new WasiError(Errno::NOTCAPABLE);
        }
        if ($desc instanceof DirectoryDescriptor) {
            $desc->at('.', false, static fn (Location $at) => HostFs::setTimes($at->target(), $atim, $mtim, $flags));

            return;
        }
        assert($desc instanceof StreamDescriptor);
        // PHP sets times by path: walk to the file again, and set them only
        // when the entry there still is the open file (not a symlink the guest
        // swapped in since)
        $walk = new DirectoryDescriptor($desc->root, '', null, Rights::ALL, Rights::ALL);
        $walk->at($desc->relative, false, static function (Location $at) use ($desc, $atim, $mtim, $flags): void {
            $here = $at->stat() ?? throw new WasiError(Errno::NOENT);
            if (Filetype::SYMBOLIC_LINK === Filetype::ofMode($here['mode'])) {
                throw new WasiError(Errno::NOTSUP);
            }
            if (!HostFs::sameFile(HostFs::call(static fn () => fstat($desc->stream)), $here)) {
                throw new WasiError(Errno::PERM);
            }
            HostFs::setTimes($at->target(), $atim, $mtim, $flags);
        });
    }

    #[Syscall('fd_pread', 'iiiIi:i')]
    public function fdPread(int $fd, int $iovs, int $count, int|I64 $offset, int $nreadPtr): void
    {
        $desc = $this->seekable($this->fds->stream($fd, Rights::FD_READ));
        $offset = self::int($offset);
        if ($offset < 0) {
            throw new WasiError(Errno::INVAL);
        }
        $vecs = $this->iovecs($iovs, $count);
        $position = (int) ftell($desc->stream);
        fseek($desc->stream, $offset);
        try {
            $read = $this->scatter($desc, $vecs);
        } finally {
            fseek($desc->stream, $position);
        }
        $this->memory->store($nreadPtr, pack('V', $read));
    }

    #[Syscall('fd_pwrite', 'iiiIi:i')]
    public function fdPwrite(int $fd, int $iovs, int $count, int|I64 $offset, int $nwrittenPtr): void
    {
        $desc = $this->seekable($this->fds->stream($fd, Rights::FD_WRITE));
        $offset = self::int($offset);
        if ($offset < 0) {
            throw new WasiError(Errno::INVAL);
        }
        $vecs = $this->iovecs($iovs, $count);
        $position = (int) ftell($desc->stream);
        // as on Linux, an append-mode descriptor writes at the end regardless
        if (0 !== ($desc->flags & self::FDFLAGS_APPEND)) {
            fseek($desc->stream, 0, SEEK_END);
        } else {
            fseek($desc->stream, $offset);
        }
        try {
            $this->checkSize($desc, (int) ftell($desc->stream) + array_sum(array_column($vecs, 1)));
            $written = $this->gather($desc, $vecs);
        } finally {
            fseek($desc->stream, $position);
        }
        $this->memory->store($nwrittenPtr, pack('V', $written));
    }

    #[Syscall('fd_prestat_get', 'ii:i')]
    public function fdPrestatGet(int $fd, int $ptr): void
    {
        $this->memory->store($ptr, pack('CxxxV', 0, strlen($this->preopen($fd))));
    }

    #[Syscall('fd_prestat_dir_name', 'iii:i')]
    public function fdPrestatDirName(int $fd, int $ptr, int $length): void
    {
        $name = $this->preopen($fd);
        if ($length < strlen($name)) {
            throw new WasiError(Errno::NAMETOOLONG);
        }
        $this->memory->store($ptr, $name);
    }

    /**
     * The guest name of a preopened directory (EBADF for other descriptors).
     */
    private function preopen(int $fd): string
    {
        $desc = $this->fds->get($fd);

        return $desc instanceof DirectoryDescriptor && null !== $desc->preopen ? $desc->preopen : throw new WasiError(Errno::BADF);
    }

    #[Syscall('fd_read', 'iiii:i')]
    public function fdRead(int $fd, int $iovs, int $count, int $nreadPtr): void
    {
        $desc = $this->fds->stream($fd, Rights::FD_READ);
        $read = $this->scatter($desc, $this->iovecs($iovs, $count));
        $this->memory->store($nreadPtr, pack('V', $read));
    }

    #[Syscall('fd_readdir', 'iiiIi:i')]
    public function fdReaddir(int $fd, int $buf, int $length, int|I64 $cookie, int $usedPtr): void
    {
        $desc = $this->fds->dir($fd, Rights::FD_READDIR);
        $cookie = self::int($cookie);
        $out = $desc->at('.', false, static function (Location $at) use ($cookie, $length): string {
            $dir = $at->target();
            $names = HostFs::call(static fn () => scandir($dir), Errno::NOENT);
            $names = ['.', '..', ...array_values(array_filter($names, static fn (string $n): bool => '.' !== $n && '..' !== $n))];
            $out = '';
            for ($i = $cookie; $i < count($names) && strlen($out) < $length; ++$i) {
                $name = $names[$i];
                // the root's parent is outside: it lists as the root itself
                $path = '' === $at->relative() && '..' === $name ? $dir : $at->child($name);
                $stat = HostFs::call(static fn () => lstat($path), Errno::IO);
                $out .= self::packU64($i + 1).self::packU64($stat['ino'])
                    .pack('VCx3', strlen($name), Filetype::ofMode($stat['mode'])->value).$name;
            }

            return substr($out, 0, $length);
        }, true);
        $this->memory->store($buf, $out);
        $this->memory->store($usedPtr, pack('V', strlen($out)));
    }

    #[Syscall('fd_renumber', 'ii:i')]
    public function fdRenumber(int $fd, int $to): void
    {
        $this->fds->renumber($fd, $to);
    }

    #[Syscall('fd_seek', 'iIii:i')]
    public function fdSeek(int $fd, int|I64 $offset, int $whence, int $newOffsetPtr): void
    {
        $desc = $this->seekable($this->fds->stream($fd));
        $offset = self::int($offset);
        $base = match ($whence) {
            0 => 0,
            1 => (int) ftell($desc->stream),
            2 => HostFs::call(static fn () => fstat($desc->stream))['size'],
            default => throw new WasiError(Errno::INVAL),
        };
        $position = $base + $offset;
        if ($position < 0 || 0 !== fseek($desc->stream, $position)) {
            throw new WasiError(Errno::INVAL);
        }
        $this->memory->store($newOffsetPtr, self::packU64($position));
    }

    #[Syscall('fd_tell', 'ii:i')]
    public function fdTell(int $fd, int $ptr): void
    {
        $desc = $this->seekable($this->fds->stream($fd));
        $this->memory->store($ptr, self::packU64((int) ftell($desc->stream)));
    }

    #[Syscall('fd_write', 'iiii:i')]
    public function fdWrite(int $fd, int $iovs, int $count, int $nwrittenPtr): void
    {
        $desc = $this->fds->stream($fd, Rights::FD_WRITE);
        $vecs = $this->iovecs($iovs, $count);
        if (0 !== ($desc->flags & self::FDFLAGS_APPEND)) {
            fseek($desc->stream, 0, SEEK_END);
        }
        $this->checkSize($desc, (int) ftell($desc->stream) + array_sum(array_column($vecs, 1)));
        $written = $this->gather($desc, $vecs);
        $this->memory->store($nwrittenPtr, pack('V', $written));
    }

    /**
     * The descriptor, which must be able to seek (files, not pipes or terminals):
     * ESPIPE otherwise.
     */
    private function seekable(StreamDescriptor $desc): StreamDescriptor
    {
        if (Filetype::REGULAR_FILE !== $desc->filetype || !stream_get_meta_data($desc->stream)['seekable']) {
            throw new WasiError(Errno::SPIPE);
        }

        return $desc;
    }

    /**
     * EFBIG when a file would grow past the size limit (standard streams have
     * none).
     */
    private function checkSize(StreamDescriptor $desc, int $size): void
    {
        if (null !== $this->fileSize && null !== $desc->root && $size > $this->fileSize) {
            $stat = HostFs::call(static fn () => fstat($desc->stream));
            if ($size > max($stat['size'], $this->fileSize)) {
                throw new WasiError(Errno::FBIG);
            }
        }
    }
}
