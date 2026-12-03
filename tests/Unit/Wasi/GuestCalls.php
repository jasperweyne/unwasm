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

use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Wasi\Calls\FdCalls;
use UnWasm\Wasi\Calls\PathCalls;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Descriptors;
use UnWasm\Wasi\Fd\DirectoryDescriptor;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\WasiError;

/**
 * Drives the WASI path and fd functions directly, against a real tree in the
 * temp directory: $base/root is the preopen, $base/outside what the guest must
 * not reach. Its helpers (expectErrno(), u32()) serve the other tests of the
 * WASI functions too.
 */
trait GuestCalls
{
    public const OFLAGS_CREAT = 1;
    public const OFLAGS_DIRECTORY = 2;
    public const OFLAGS_TRUNC = 8;

    private string $base;
    private string $root;
    private Memory $memory;
    private Descriptors $fds;
    private PathCalls $path;
    private FdCalls $fd;
    private int $preopen;
    private int $heap = 16;

    /**
     * Makes the tree and the preopen (skipped where symlinks cannot be made).
     */
    private function setUpGuest(int $rights = Rights::DIRECTORY, int $inheriting = Rights::ALL, ?int $fileSize = null, int $pages = 2): void
    {
        $this->base = sys_get_temp_dir().'/unwasm-guest-'.bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->dumpFile("{$this->base}/outside/secret", 'TOP SECRET');
        $fs->mkdir("{$this->base}/root");
        $this->base = (string) realpath($this->base);
        $this->root = "{$this->base}/root";
        if (!@symlink('probe', "{$this->base}/outside/.probe")) {
            self::markTestSkipped('symlinks cannot be created here');
        }
        unlink("{$this->base}/outside/.probe");

        $this->memory = new Memory($pages);
        $this->fds = new Descriptors();
        $this->preopen = $this->fds->add(new DirectoryDescriptor($this->root, '', '/', $rights, $inheriting));
        $this->path = new PathCalls($this->memory, $this->fds);
        $this->fd = new FdCalls($this->memory, $this->fds, $fileSize);
    }

    private function tearDownGuest(): void
    {
        if (isset($this->base)) {
            (new Filesystem())->remove($this->base);
        }
    }

    /** @param \Closure(): mixed $call */
    private function expectErrno(Errno $errno, \Closure $call): void
    {
        try {
            $call();
            self::fail("expected {$errno->name}");
        } catch (WasiError $e) {
            self::assertSame($errno, $e->errno, "expected {$errno->name}, got {$e->errno->name}");
        }
    }

    private function openDir(int $fd, string $path): int
    {
        return $this->open($fd, $path, self::OFLAGS_DIRECTORY);
    }

    private function open(int $fd, string $path, int $oflags = 0, int $rights = Rights::FILE): int
    {
        [$ptr, $len] = $this->str($path);
        $out = $this->alloc(4);
        $this->path->pathOpen($fd, 1, $ptr, $len, $oflags, 0 !== ($oflags & self::OFLAGS_DIRECTORY) ? Rights::DIRECTORY : $rights, Rights::ALL, 0, $out);

        return self::u32($this->memory->load($out, 4));
    }

    /** @return array<string, int> name => inode, as fd_readdir gives them */
    private function readdirInodes(int $fd): array
    {
        $buf = $this->alloc(4096);
        $used = $this->alloc(4);
        $this->fd->fdReaddir($fd, $buf, 4096, 0, $used);
        $raw = $this->memory->load($buf, self::u32($this->memory->load($used, 4)));
        $entries = [];
        for ($o = 0; $o + 24 <= strlen($raw);) {
            $length = self::u32(substr($raw, $o + 16, 4));
            $entries[substr($raw, $o + 24, $length)] = self::u32(substr($raw, $o + 8, 4));
            $o += 24 + $length;
        }

        return $entries;
    }

    /** @return array{int, int} pointer and length of $s in memory */
    private function str(string $s): array
    {
        $ptr = $this->alloc(strlen($s));
        $this->memory->store($ptr, $s);

        return [$ptr, strlen($s)];
    }

    private function alloc(int $bytes): int
    {
        $ptr = $this->heap;
        $this->heap += $bytes + 8;

        return $ptr;
    }

    private static function u32(string $bytes): int
    {
        $value = unpack('V', $bytes);
        self::assertIsArray($value);
        self::assertIsInt($value[1]);

        return $value[1];
    }
}
