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
 * The descriptor table: descriptor numbers to open files, streams and
 * directories. A number that is not open is EBADF. It holds at most $max
 * descriptors (EMFILE), so a guest cannot use up the host process's.
 *
 * @internal
 */
final class Descriptors
{
    /** @var array<int, Descriptor> */
    private array $fds = [];

    public function __construct(
        private readonly int $max = 1024,
    ) {
    }

    public function get(int $fd): Descriptor
    {
        return $this->fds[$fd] ?? throw new WasiError(Errno::BADF);
    }

    public function has(int $fd): bool
    {
        return isset($this->fds[$fd]);
    }

    /** A file or stream, which must have $right (EBADF otherwise). */
    public function stream(int $fd, int $right = 0): StreamDescriptor
    {
        $desc = $this->get($fd);
        if (!$desc instanceof StreamDescriptor) {
            throw new WasiError($desc instanceof DirectoryDescriptor ? Errno::ISDIR : Errno::BADF);
        }
        if (($desc->rightsBase & $right) !== $right) {
            throw new WasiError(Errno::BADF);
        }

        return $desc;
    }

    /** A directory, which must have $rights (ENOTCAPABLE otherwise). */
    public function dir(int $fd, int $rights = 0): DirectoryDescriptor
    {
        $desc = $this->get($fd);
        if (!$desc instanceof DirectoryDescriptor) {
            throw new WasiError(Errno::NOTDIR);
        }

        if (($desc->rightsBase & $rights) !== $rights) {
            throw new WasiError(Errno::NOTCAPABLE);
        }

        return $desc;
    }

    /**
     * Adds a descriptor at the lowest free number from $from; returns the
     * number (EMFILE when full).
     */
    public function add(Descriptor $desc, int $from = 0): int
    {
        if (count($this->fds) >= $this->max) {
            throw new WasiError(Errno::MFILE);
        }
        $fd = $from;
        while (isset($this->fds[$fd])) {
            ++$fd;
        }
        $this->fds[$fd] = $desc;

        return $fd;
    }

    /**
     * Closes a descriptor; what the host gave (standard streams, sockets) stays
     * open on the host.
     */
    public function close(int $fd): void
    {
        $desc = $this->get($fd);
        if ($desc instanceof StreamDescriptor && $desc->owned) {
            fclose($desc->stream);
        }
        unset($this->fds[$fd]);
    }

    /** Moves a descriptor to another open number, closing what was there. */
    public function renumber(int $fd, int $to): void
    {
        $desc = $this->get($fd);
        $this->get($to);
        if ($fd !== $to) {
            $this->close($to);
            $this->fds[$to] = $desc;
            unset($this->fds[$fd]);
        }
    }
}
