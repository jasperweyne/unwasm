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

use UnWasm\Runtime\Math\Target32\I64;

/**
 * WASI preview1 rights. They are u64 bit sets, but all defined rights fit in 30
 * bits, so they are ints on any host.
 *
 * @internal
 */
final class Rights
{
    public const FD_READ = 1 << 1;
    public const FD_FDSTAT_SET_FLAGS = 1 << 3;
    public const FD_WRITE = 1 << 6;
    public const FD_ALLOCATE = 1 << 8;
    public const PATH_CREATE_DIRECTORY = 1 << 9;
    public const PATH_CREATE_FILE = 1 << 10;
    public const PATH_LINK_SOURCE = 1 << 11;
    public const PATH_LINK_TARGET = 1 << 12;
    public const PATH_OPEN = 1 << 13;
    public const FD_READDIR = 1 << 14;
    public const PATH_READLINK = 1 << 15;
    public const PATH_RENAME_SOURCE = 1 << 16;
    public const PATH_RENAME_TARGET = 1 << 17;
    public const PATH_FILESTAT_GET = 1 << 18;
    public const PATH_FILESTAT_SET_SIZE = 1 << 19;
    public const PATH_FILESTAT_SET_TIMES = 1 << 20;
    public const FD_FILESTAT_GET = 1 << 21;
    public const FD_FILESTAT_SET_SIZE = 1 << 22;
    public const FD_FILESTAT_SET_TIMES = 1 << 23;
    public const PATH_SYMLINK = 1 << 24;
    public const PATH_REMOVE_DIRECTORY = 1 << 25;
    public const PATH_UNLINK_FILE = 1 << 26;
    public const POLL_FD_READWRITE = 1 << 27;
    public const SOCK_SHUTDOWN = 1 << 28;
    public const SOCK_ACCEPT = 1 << 29;

    /** All rights (bits 0-29). */
    public const ALL = (1 << 30) - 1;

    /**
     * The rights of a regular file: fd_datasync, fd_read, fd_seek,
     * fd_fdstat_set_flags, fd_sync, fd_tell, fd_write, fd_advise, fd_allocate
     * (bits 0-8), fd_filestat_get, _set_size, _set_times (21-23) and
     * poll_fd_readwrite (27).
     */
    public const FILE = 0x1FF | (0x7 << 21) | (1 << 27);

    /**
     * The rights of a directory: fd_fdstat_set_flags, fd_sync, fd_advise, the
     * path rights and fd_readdir (9-20), fd_filestat_get, _set_times (21, 23)
     * and path_symlink, _remove_directory, _unlink_file (24-26).
     */
    public const DIRECTORY = (1 << 3) | (1 << 4) | (1 << 7) | (0xFFF << 9) | (1 << 21) | (1 << 23) | (0x7 << 24);

    /**
     * The rights of a connected socket: fd_read, fd_fdstat_set_flags, fd_write,
     * fd_filestat_get, poll_fd_readwrite and sock_shutdown.
     */
    public const SOCKET = self::FD_READ | self::FD_FDSTAT_SET_FLAGS | self::FD_WRITE | self::FD_FILESTAT_GET
        | self::POLL_FD_READWRITE | self::SOCK_SHUTDOWN;

    /**
     * The rights of a listening socket: sock_accept, fd_fdstat_set_flags,
     * fd_filestat_get and poll_fd_readwrite.
     */
    public const LISTENER = self::SOCK_ACCEPT | self::FD_FDSTAT_SET_FLAGS | self::FD_FILESTAT_GET | self::POLL_FD_READWRITE;

    /** The rights of a standard stream, besides reading or writing. */
    public const STDIO = self::POLL_FD_READWRITE | self::FD_FDSTAT_SET_FLAGS | self::FD_FILESTAT_GET;

    /** Rights from an i64 argument (only bits 0-29 are defined). */
    public static function of(int|I64 $value): int
    {
        return ($value instanceof I64 ? $value->lo : $value) & self::ALL;
    }
}
