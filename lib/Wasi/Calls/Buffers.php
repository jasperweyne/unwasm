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

use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Filetype;
use UnWasm\Wasi\Fd\StreamDescriptor;
use UnWasm\Wasi\HostFs;
use UnWasm\Wasi\WasiError;

/**
 * Reads and writes between streams and guest buffers (`iovec` arrays), for the
 * fd and sock functions. They go through guest memory in chunks, with the
 * buffers checked first, so a guest cannot make the host allocate what it names
 * (a 4 GiB buffer, say).
 *
 * Sockets read as recv() does: they wait for the first bytes only (or, with
 * $waitAll, for all of them), and a non-blocking one with nothing to read is
 * EAGAIN. PHP's socket timeout (default_socket_timeout) does not apply: a
 * blocking socket waits as long as it takes.
 *
 * @internal
 */
trait Buffers
{
    /** Bytes read or written at a time. */
    private const CHUNK = 65536;

    /**
     * The `iovec`/`ciovec` array at $ptr, as [pointer, length] pairs, each
     * checked to be in bounds (EFAULT before anything is read or written).
     *
     * @return list<array{int, int}>
     */
    private function iovecs(int $ptr, int $count): array
    {
        $vecs = [];
        $data = self::guestBytes($this->memory, $ptr, 8 * $count);
        for ($i = 0; $i < $count; ++$i) {
            $vec = self::unpack('Vbuf/Vlen', $data, 8 * $i);
            $this->memory->checkBounds($vec['buf'], $vec['len']);
            $vecs[] = [$vec['buf'], $vec['len']];
        }

        return $vecs;
    }

    /**
     * Writes the buffers, a chunk at a time, until a write falls short; returns
     * the bytes written.
     *
     * @param list<array{int, int}> $iovecs
     */
    private function gather(StreamDescriptor $desc, array $iovecs): int
    {
        $socket = Filetype::SOCKET_STREAM === $desc->filetype;
        $total = 0;
        foreach ($iovecs as [$ptr, $length]) {
            for ($done = 0; $done < $length;) {
                $chunk = $this->memory->load($ptr + $done, min(self::CHUNK, $length - $done));
                // a peer that is gone is EPIPE (PHP sends without SIGPIPE)
                $written = HostFs::call(static fn () => fwrite($desc->stream, $chunk), $socket ? Errno::PIPE : Errno::IO);
                $total += $written;
                $done += $written;
                if ($written < strlen($chunk) && !($socket && self::waits($desc))) {
                    if (0 === $total && $socket) {
                        throw new WasiError(0 !== ($desc->flags & FdCalls::FDFLAGS_NONBLOCK) ? Errno::AGAIN : Errno::PIPE);
                    }

                    return $total;
                }
            }
        }

        return $total;
    }

    /**
     * Reads into the buffers, a chunk at a time, until a read falls short;
     * returns the bytes read (0 at the end).
     *
     * @param list<array{int, int}> $iovecs
     * @param bool                  $waitAll for a socket: wait to fill them all
     */
    private function scatter(StreamDescriptor $desc, array $iovecs, bool $waitAll = false): int
    {
        $socket = Filetype::SOCKET_STREAM === $desc->filetype;
        $total = 0;
        foreach ($iovecs as [$ptr, $length]) {
            for ($done = 0; ($want = min(self::CHUNK, $length - $done)) > 0;) {
                // past the first bytes, a socket reads only what has come
                [$read, $write, $except] = [[$desc->stream], null, null];
                if ($socket && $total > 0 && !$waitAll && 0 === (int) @stream_select($read, $write, $except, 0)) {
                    return $total;
                }
                $data = (string) fread($desc->stream, $want);
                if ($socket && '' === $data && !feof($desc->stream)) {
                    if (self::waits($desc)) {
                        continue;
                    }
                    if (0 === $total) {
                        throw new WasiError(0 !== ($desc->flags & FdCalls::FDFLAGS_NONBLOCK) ? Errno::AGAIN : Errno::CONNRESET);
                    }

                    return $total;
                }
                $this->memory->store($ptr + $done, $data);
                $total += strlen($data);
                $done += strlen($data);
                if ('' === $data || (strlen($data) < $want && !($socket && $waitAll))) {
                    return $total;
                }
            }
        }

        return $total;
    }

    /**
     * Whether a socket that did not get through should be tried again: a
     * blocking one, which only PHP's socket timeout stopped.
     */
    private static function waits(StreamDescriptor $desc): bool
    {
        return 0 === ($desc->flags & FdCalls::FDFLAGS_NONBLOCK) && stream_get_meta_data($desc->stream)['timed_out'];
    }
}
