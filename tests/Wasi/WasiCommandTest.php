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

namespace UnWasm\Tests\Wasi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;
use UnWasm\Tests\TestCompiler;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Wasi;

/**
 * WASI commands (tests/Wasi/fixtures) run through the PHP API: what only the
 * host sees, such as stdout and the exit code, and the Wasi options.
 */
final class WasiCommandTest extends TestCase
{
    /** @return iterable<string, array{Target}> */
    public static function targets(): iterable
    {
        yield 'int64' => [Target::Int64];
        yield 'int32' => [Target::Int32];
    }

    #[DataProvider('targets')]
    public function testRunsACommand(Target $target): void
    {
        $stdout = fopen('php://memory', 'w+');
        self::assertIsResource($stdout);
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2024-01-02T03:04:05.123456Z');
            }
        };
        $wasi = new Wasi(args: ['basics'], preopens: ['/' => __DIR__.'/fixtures'], stdout: $stdout, clock: $clock);
        $instance = self::instantiate($target, 'basics.wat', $wasi);

        self::assertSame(7, $wasi->start($instance));
        rewind($stdout);
        self::assertSame("hello\n", stream_get_contents($stdout));
        $memory = $instance->export('memory');
        self::assertInstanceOf(Memory::class, $memory);
        // 1704164645.123456 s in ns, little-endian (also on 32-bit PHP)
        self::assertSame(strrev(hex2bin('17a668b7375cfc00') ?: ''), $memory->load(64, 8));
        self::assertSame(pack('V', Errno::PERM->value), $memory->load(72, 4), 'a path may not leave the preopen');
    }

    public function testTakesI32ArgumentsAsUnsigned(): void
    {
        $wasi = new Wasi();
        $instance = self::instantiate(Target::Int32, 'exit.wat', $wasi);

        // on 32-bit PHP a u32 past 2^31 does not fit an int
        self::assertSame(\PHP_INT_SIZE === 8 ? 0xFFFFFFFF : -1, $wasi->start($instance));
    }

    public function testServesAConnectionOnAListener(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, "no listener on the loopback interface: $error ($errno)");
        $client = stream_socket_client('tcp://'.stream_socket_get_name($server, false));
        self::assertIsResource($client);
        fwrite($client, 'ping');
        // without preopens, the listener is fd 3
        $wasi = new Wasi(listeners: [$server]);

        self::assertSame(0, $wasi->start(self::instantiate(Platform::host()->bestTarget(), 'echo-socket.wat', $wasi)));
        self::assertSame('ping', fread($client, 10));
        self::assertSame('', fread($client, 10), 'the module closed the connection');
        self::assertNotFalse(stream_socket_get_name($server, false), 'the listener stays open on the host');
    }

    public function testPreopenMustExist(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Wasi(preopens: ['/' => __DIR__.'/no-such-directory']);
    }

    private static function instantiate(Target $target, string $fixture, Wasi $wasi): CompiledModule
    {
        if (!Platform::host()->supports($target)) {
            self::markTestSkipped("the {$target->value} target does not run on this PHP build");
        }
        $class = TestCompiler::get()->module((string) file_get_contents(__DIR__."/fixtures/$fixture"), $target);
        $linker = new Linker();
        $linker->register(Wasi::MODULE, $wasi);

        return $linker->instantiate($class);
    }
}
