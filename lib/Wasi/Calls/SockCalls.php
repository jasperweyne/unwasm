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
use UnWasm\Wasi\Abi;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Descriptors;
use UnWasm\Wasi\Fd\Filetype;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\Fd\StreamDescriptor;
use UnWasm\Wasi\WasiError;

/**
 * WASI functions on sockets (`sock_*`). In preview1 a guest cannot open sockets:
 * it accepts connections on listening sockets the host gives it (see
 * {@see \UnWasm\Wasi\Wasi}), and reads and writes those (fd_read and fd_write
 * work on them too). PHP's socket streams do it all; the sockets extension is
 * only needed for a host to give a \Socket.
 *
 * @internal
 */
final class SockCalls
{
    use Abi;
    use Buffers;

    private const RIFLAGS_RECV_PEEK = 1;
    private const RIFLAGS_RECV_WAITALL = 2;

    public function __construct(
        private readonly Memory $memory,
        private readonly Descriptors $fds,
    ) {
    }

    /**
     * Accepts a connection; a non-blocking listener with none waiting is EAGAIN.
     */
    #[Syscall('sock_accept', 'iii:i')]
    public function sockAccept(int $fd, int $flags, int $fdPtr): void
    {
        $listener = $this->socket($fd, Rights::SOCK_ACCEPT);
        if (0 !== ($flags & ~FdCalls::FDFLAGS_NONBLOCK)) {
            throw new WasiError(Errno::INVAL);
        }
        $nonblocking = (bool) ($listener->flags & FdCalls::FDFLAGS_NONBLOCK);
        $stream = @stream_socket_accept($listener->stream, $nonblocking ? 0 : -1);
        if (false === $stream) {
            throw new WasiError($nonblocking ? Errno::AGAIN : Errno::CONNABORTED);
        }
        // unbuffered, so fd_read, sock_recv and peeking see the same bytes
        stream_set_read_buffer($stream, 0);
        stream_set_blocking($stream, 0 === ($flags & FdCalls::FDFLAGS_NONBLOCK));
        try {
            $number = $this->fds->add(new StreamDescriptor($stream, null, '', Filetype::SOCKET_STREAM, $listener->rightsInheriting & Rights::SOCKET, $listener->rightsInheriting, $flags, owned: true));
        } catch (WasiError $e) {
            fclose($stream);

            throw $e;
        }
        $this->memory->store($fdPtr, pack('V', $number));
    }

    #[Syscall('sock_recv', 'iiiiii:i')]
    public function sockRecv(int $fd, int $iovs, int $count, int $flags, int $sizePtr, int $flagsPtr): void
    {
        $desc = $this->socket($fd, Rights::FD_READ);
        if (0 !== ($flags & ~(self::RIFLAGS_RECV_PEEK | self::RIFLAGS_RECV_WAITALL))) {
            throw new WasiError(Errno::INVAL);
        }
        $vecs = $this->iovecs($iovs, $count);
        $length = min(self::CHUNK, array_sum(array_column($vecs, 1)));
        if (0 !== ($flags & self::RIFLAGS_RECV_PEEK) && $length > 0) {
            // what has come (waiting for some, when blocking), left to be read
            do {
                $data = (string) @stream_socket_recvfrom($desc->stream, $length, STREAM_PEEK);
            } while ('' === $data && !feof($desc->stream) && self::waits($desc));
            if ('' === $data && !feof($desc->stream) && 0 !== ($desc->flags & FdCalls::FDFLAGS_NONBLOCK)) {
                throw new WasiError(Errno::AGAIN);
            }
            $received = strlen($data);
            foreach ($vecs as [$ptr, $length]) {
                $this->memory->store($ptr, substr($data, 0, $length));
                $data = substr($data, $length);
            }
        } else {
            $received = $this->scatter($desc, $vecs, (bool) ($flags & self::RIFLAGS_RECV_WAITALL));
        }
        // no roflags: a stream socket does not truncate
        $this->memory->store($sizePtr, pack('V', $received));
        $this->memory->store($flagsPtr, pack('v', 0));
    }

    #[Syscall('sock_send', 'iiiii:i')]
    public function sockSend(int $fd, int $iovs, int $count, int $flags, int $sizePtr): void
    {
        $desc = $this->socket($fd, Rights::FD_WRITE);
        // (no siflags are defined)
        $this->memory->store($sizePtr, pack('V', $this->gather($desc, $this->iovecs($iovs, $count))));
    }

    #[Syscall('sock_shutdown', 'ii:i')]
    public function sockShutdown(int $fd, int $how): void
    {
        $desc = $this->socket($fd, Rights::SOCK_SHUTDOWN);
        $mode = match ($how) {
            1 => STREAM_SHUT_RD,
            2 => STREAM_SHUT_WR,
            3 => STREAM_SHUT_RDWR,
            default => throw new WasiError(Errno::INVAL),
        };
        if (!@stream_socket_shutdown($desc->stream, $mode)) {
            throw new WasiError(Errno::NOTCONN);
        }
    }

    /** A socket, which must have $right (ENOTSOCK for another descriptor). */
    private function socket(int $fd, int $right): StreamDescriptor
    {
        $desc = $this->fds->get($fd);
        if (!$desc instanceof StreamDescriptor || Filetype::SOCKET_STREAM !== $desc->filetype) {
            throw new WasiError(Errno::NOTSOCK);
        }
        if (0 === ($desc->rightsBase & $right)) {
            throw new WasiError(Errno::NOTCAPABLE);
        }

        return $desc;
    }
}
