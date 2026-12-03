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
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Wasi\Calls\EnvironmentCalls;
use UnWasm\Wasi\Calls\FdCalls;
use UnWasm\Wasi\Calls\PathCalls;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Descriptors;
use UnWasm\Wasi\Fd\DirectoryDescriptor;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\Limits;
use UnWasm\Wasi\SystemClock;

/**
 * A guest may not make the host allocate, open, write or wait without bound:
 * what it names is checked against guest memory and the Limits.
 */
#[CoversClass(FdCalls::class)]
#[CoversClass(EnvironmentCalls::class)]
#[CoversClass(Descriptors::class)]
#[CoversClass(Limits::class)]
final class GuestLimitsTest extends TestCase
{
    use GuestCalls;

    protected function tearDown(): void
    {
        $this->tearDownGuest();
    }

    public function testAHugeReadBufferIsAFaultNotAnAllocation(): void
    {
        $this->setUpGuest();
        file_put_contents("{$this->root}/small", 'hello');
        $fd = $this->open($this->preopen, 'small');
        $iov = $this->alloc(8);
        // 4 GiB, far past the 128 KiB of memory: PHP's fread() would allocate
        // it all first
        $this->memory->store($iov, pack('VV', 64, 0xFFFFFF00));

        $reads = [
            'fdRead' => fn () => $this->fd->fdRead($fd, $iov, 1, 0),
            'fdPread' => fn () => $this->fd->fdPread($fd, $iov, 1, 0, 0),
        ];
        foreach ($reads as $call => $read) {
            try {
                $read();
                self::fail("$call read into a buffer past memory");
            } catch (Trap $e) {
                self::assertSame('out of bounds memory access', $e->getMessage());
            }
        }
    }

    public function testReadsAndWritesSpanChunks(): void
    {
        $this->setUpGuest(pages: 8);
        $fd = $this->open($this->preopen, 'big', self::OFLAGS_CREAT);
        $data = random_bytes(200_000);
        $this->memory->store(1024, $data);
        // the same 200 KB twice, as two buffers
        $this->memory->store(0, pack('VVVV', 1024, 200_000, 1024, 200_000));
        $this->fd->fdWrite($fd, 0, 2, 16);
        self::assertSame(400_000, self::u32($this->memory->load(16, 4)));
        self::assertSame($data.$data, file_get_contents("{$this->root}/big"));

        $this->memory->store(0, pack('VVVV', 210_000, 150_000, 360_000, 150_000));
        $this->fd->fdPread($fd, 0, 2, 50_000, 16);
        self::assertSame(300_000, self::u32($this->memory->load(16, 4)));
        self::assertSame(substr($data.$data, 50_000, 300_000), $this->memory->load(210_000, 300_000));
    }

    public function testRandomGetFillsLargeBuffersChunkByChunk(): void
    {
        $this->setUpGuest(pages: 4);
        (new EnvironmentCalls($this->memory, [], [], new SystemClock(), new Randomizer(new Mt19937(1))))->randomGet(0, 200_000);

        self::assertSame((new Randomizer(new Mt19937(1)))->getBytes(65536), $this->memory->load(0, 65536));
        self::assertNotSame(str_repeat("\0", 100), $this->memory->load(199_900, 100));
    }

    public function testTheDescriptorTableIsBounded(): void
    {
        $this->setUpGuest();
        file_put_contents("{$this->root}/f", '');
        $fds = new Descriptors(2);
        $fds->add(new DirectoryDescriptor($this->root, '', '/', Rights::DIRECTORY, Rights::ALL));
        $this->path = new PathCalls($this->memory, $fds);
        $this->open(0, 'f');

        $this->expectErrno(Errno::MFILE, fn () => $this->open(0, 'f'));
    }

    public function testFilesMayNotGrowPastTheSizeLimit(): void
    {
        $this->setUpGuest(fileSize: 10);
        $fd = $this->open($this->preopen, 'f', self::OFLAGS_CREAT);
        [$ptr] = $this->str(str_repeat('x', 11));
        $iov = $this->alloc(8);

        $this->memory->store($iov, pack('VV', $ptr, 11));
        $this->expectErrno(Errno::FBIG, fn () => $this->fd->fdWrite($fd, $iov, 1, 0));
        $this->expectErrno(Errno::FBIG, fn () => $this->fd->fdPwrite($fd, $iov, 1, 0, 0));
        $this->expectErrno(Errno::FBIG, fn () => $this->fd->fdFilestatSetSize($fd, 11));
        $this->expectErrno(Errno::FBIG, fn () => $this->fd->fdAllocate($fd, 5, 6));

        $this->memory->store($iov, pack('VV', $ptr, 10));
        $this->fd->fdWrite($fd, $iov, 1, 0);
        $this->fd->fdFilestatSetSize($fd, 4);
        self::assertSame('xxxx', file_get_contents("{$this->root}/f"));
    }

    public function testLimitsMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Limits(descriptors: 0);
    }
}
