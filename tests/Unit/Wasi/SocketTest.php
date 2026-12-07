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

namespace UnWasm\Tests\Unit\Wasi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Wasi\Calls\Buffers;
use UnWasm\Wasi\Calls\FdCalls;
use UnWasm\Wasi\Calls\PollCalls;
use UnWasm\Wasi\Calls\SockCalls;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Descriptors;
use UnWasm\Wasi\Fd\Filetype;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\Fd\StreamDescriptor;
use UnWasm\Wasi\Wasi;

/**
 * Sockets, driven through the WASI functions against a loopback listener (fd 0)
 * and a client connected to it from the test.
 *
 * Memory: an iovec at 0 (8 bytes at 64), the sizes at 16, the roflags at 20,
 * the accepted descriptor at 24, poll subscriptions at 256, events at 512 and
 * their count at 1024.
 */
#[CoversClass(SockCalls::class)]
#[CoversClass(Buffers::class)]
#[CoversClass(PollCalls::class)]
final class SocketTest extends TestCase
{
    use GuestCalls;

    private SockCalls $sock;
    private PollCalls $poll;

    /** @var resource */
    private mixed $server;

    /** @var resource */
    private mixed $client;

    protected function setUp(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, "no listener on the loopback interface: $error ($errno)");
        $this->server = $server;
        $this->memory = new Memory(1);
        $this->fds = new Descriptors();
        $this->fds->add(new StreamDescriptor($server, null, '', Filetype::SOCKET_STREAM, Rights::LISTENER, Rights::SOCKET));
        $this->sock = new SockCalls($this->memory, $this->fds);
        $this->fd = new FdCalls($this->memory, $this->fds);
        $this->poll = new PollCalls($this->memory, $this->fds);
        $this->memory->store(0, pack('VV', 64, 8));
    }

    public function testAcceptsAndTalks(): void
    {
        $conn = $this->connect();
        fwrite($this->client, 'ping');

        self::assertSame('ping', $this->recv($conn));
        $this->memory->store(64, 'pong');
        $this->memory->store(0, pack('VV', 64, 4));
        $this->sock->sockSend($conn, 0, 1, 0, 16);
        self::assertSame('pong', fread($this->client, 10));
        // fd_read and fd_write work on it too
        fwrite($this->client, 'more');
        $this->memory->store(0, pack('VV', 64, 8));
        $this->fd->fdRead($conn, 0, 1, 16);
        self::assertSame('more', $this->memory->load(64, $this->word(16)));
    }

    public function testANonBlockingListenerWithNoConnectionIsEagain(): void
    {
        $this->fd->fdFdstatSetFlags(0, FdCalls::FDFLAGS_NONBLOCK);
        $this->expectErrno(Errno::AGAIN, fn () => $this->sock->sockAccept(0, 0, 24));
    }

    public function testPeeksWithoutConsuming(): void
    {
        $conn = $this->connect();
        fwrite($this->client, 'abc');

        self::assertSame('abc', $this->recv($conn, 1));
        self::assertSame('abc', $this->recv($conn));
    }

    public function testWaitsForAllWithWaitall(): void
    {
        $conn = $this->connect();
        fwrite($this->client, 'abcd');
        fflush($this->client);
        usleep(20000);
        fwrite($this->client, 'efgh');

        self::assertSame('abcdefgh', $this->recv($conn, 2));
    }

    public function testANonBlockingConnectionWithNothingToReadIsEagain(): void
    {
        $conn = $this->connect(FdCalls::FDFLAGS_NONBLOCK);
        $this->expectErrno(Errno::AGAIN, fn () => $this->recv($conn));
    }

    public function testReadsNothingAtTheEnd(): void
    {
        $conn = $this->connect();
        fclose($this->client);

        self::assertSame('', $this->recv($conn));
    }

    public function testSendingToAPeerThatIsGoneIsEpipe(): void
    {
        $conn = $this->connect();
        fclose($this->client);
        usleep(20000);
        $this->memory->store(0, pack('VV', 64, 1024));
        // the first send may still go out; one after the peer's reset does not
        $this->expectErrno(Errno::PIPE, function () use ($conn): void {
            for ($i = 0; $i < 10; ++$i) {
                $this->sock->sockSend($conn, 0, 1, 0, 16);
                usleep(20000);
            }
        });
    }

    public function testShutsDownWriting(): void
    {
        $conn = $this->connect();
        $this->sock->sockShutdown($conn, 2);

        self::assertSame('', fread($this->client, 10));
        self::assertTrue(feof($this->client));
        $this->expectErrno(Errno::INVAL, fn () => $this->sock->sockShutdown($conn, 4));
    }

    public function testClosingAConnectionClosesItButNotTheListener(): void
    {
        $conn = $this->connect();
        $this->fd->fdClose($conn);
        $this->fd->fdClose(0);

        self::assertSame('', fread($this->client, 10));
        self::assertNotFalse(stream_socket_get_name($this->server, false), 'the host keeps its listener');
    }

    public function testTheRightsAreChecked(): void
    {
        // (sock.wast: the type)
        $conn = $this->connect();
        $this->expectErrno(Errno::NOTCAPABLE, fn () => $this->sock->sockAccept($conn, 0, 24));
        $this->expectErrno(Errno::NOTCAPABLE, fn () => $this->recv(0));
    }

    public function testPollWaitsForAConnectionOrTheClock(): void
    {
        // a read subscription on the listener, and a 2 s clock
        $subscriptions = pack('VVCx7V', 1, 0, 1, 0).str_repeat("\0", 28)
            .pack('VVCx7VVVVVVv', 2, 0, 0, 1, 0, 2_000_000_000, 0, 0, 0, 0).str_repeat("\0", 6);
        $this->memory->store(256, $subscriptions);
        $this->client = $this->newClient();
        $this->poll->pollOneoff(256, 512, 2, 1024);
        self::assertSame(1, $this->word(1024), 'only the listener is ready');
        self::assertSame(1, $this->word(512));

        // without a connection waiting, the clock runs out: 10 ms
        stream_socket_accept($this->server, -1);
        $this->memory->store(256 + 48 + 24, pack('V', 10_000_000));
        $start = hrtime(true);
        $this->poll->pollOneoff(256, 512, 2, 1024);
        self::assertSame(1, $this->word(1024), 'only the clock fired');
        self::assertSame(2, $this->word(512));
        self::assertGreaterThanOrEqual(10e6, hrtime(true) - $start);
    }

    public function testWasiTakesListenersAfterThePreopens(): void
    {
        new Wasi(preopens: ['/' => __DIR__], listeners: [$this->server]);

        $this->expectException(\InvalidArgumentException::class);
        new Wasi(listeners: [fopen('php://memory', 'r')]);
    }

    #[RequiresPhpExtension('sockets')]
    public function testWasiTakesASocketFromTheSocketsExtension(): void
    {
        $socket = socket_create_listen(0);
        self::assertInstanceOf(\Socket::class, $socket);
        new Wasi(listeners: [$socket]);
    }

    /** Connects a client and accepts it: the connection's descriptor. */
    private function connect(int $flags = 0): int
    {
        $this->client = $this->newClient();
        $this->sock->sockAccept(0, $flags, 24);

        return $this->word(24);
    }

    /** @return resource */
    private function newClient(): mixed
    {
        $client = stream_socket_client('tcp://'.stream_socket_get_name($this->server, false));
        self::assertIsResource($client);

        return $client;
    }

    /** sock_recv into the iovec at 0: what it read. */
    private function recv(int $fd, int $flags = 0): string
    {
        $this->sock->sockRecv($fd, 0, 1, $flags, 16, 20);

        return $this->memory->load(64, $this->word(16));
    }

    /** The u32 at an offset in memory. */
    private function word(int $offset): int
    {
        return self::u32($this->memory->load($offset, 4));
    }
}
