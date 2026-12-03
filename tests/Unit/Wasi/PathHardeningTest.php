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
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Wasi\Calls\FdCalls;
use UnWasm\Wasi\Calls\PathCalls;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Location;
use UnWasm\Wasi\Fd\Walk;

/**
 * What a guest leaves behind for others must be safe too: no symlinks that
 * climb out, no hard links that re-anchor one, no files others may read. And
 * walking may not cost more than the path's length.
 *
 *     root/file
 *     root/sub/
 */
#[CoversClass(PathCalls::class)]
#[CoversClass(FdCalls::class)]
#[CoversClass(Walk::class)]
final class PathHardeningTest extends TestCase
{
    use GuestCalls;

    protected function setUp(): void
    {
        $this->setUpGuest();
        (new Filesystem())->dumpFile("{$this->root}/file", 'data');
        mkdir("{$this->root}/sub");
    }

    protected function tearDown(): void
    {
        $this->tearDownGuest();
    }

    public function testSymlinksMayNotClimbAboveTheRoot(): void
    {
        $sub = $this->openDir($this->preopen, 'sub');

        $this->expectErrno(Errno::PERM, fn () => $this->symlink($this->preopen, '../outside/secret', 'up'));
        $this->expectErrno(Errno::PERM, fn () => $this->symlink($this->preopen, 'sub/../../outside', 'up'));
        $this->expectErrno(Errno::PERM, fn () => $this->symlink($sub, '../../outside', 'up'));
        self::assertFalse(is_link("{$this->root}/up") || is_link("{$this->root}/sub/up"));

        // inside the root, a symlink may climb
        $this->symlink($sub, '../file', 'back');
        self::assertSame('../file', readlink("{$this->root}/sub/back"));
        self::assertSame([], glob("{$this->root}/.unwasm-*"), 'the staged symlink is gone');
    }

    public function testHardLinksToSymlinksAreRefused(): void
    {
        // linked into sub/, ../file would be relative to another directory
        symlink('file', "{$this->root}/link");

        $this->expectErrno(Errno::PERM, fn () => $this->link('link', 'sub/link'));
    }

    public function testHardLinksAndRenamesWorkAcrossDirectories(): void
    {
        $this->link('file', 'sub/linked');
        self::assertSame(fileinode("{$this->root}/file"), fileinode("{$this->root}/sub/linked"));

        $this->path->pathRename($this->preopen, ...[...$this->str('sub/linked'), $this->preopen, ...$this->str('renamed')]);
        self::assertFileDoesNotExist("{$this->root}/sub/linked");
        self::assertSame(fileinode("{$this->root}/file"), fileinode("{$this->root}/renamed"));
        self::assertSame([], glob("{$this->root}/.unwasm-*"), 'the staged entries are gone');
    }

    public function testNewFilesAndDirectoriesAreTheHostUsersOnly(): void
    {
        $this->open($this->preopen, 'new', self::OFLAGS_CREAT);
        $this->path->pathCreateDirectory($this->preopen, ...$this->str('dir'));

        self::assertSame(0o600, fileperms("{$this->root}/new") & 0o777);
        self::assertSame(0, fileperms("{$this->root}/dir") & 0o077);
    }

    public function testTheRootsParentListsAsTheRootItself(): void
    {
        // the low 32 bits, as readdirInodes() reads them (all of an inode on 32-bit PHP)
        $inode = (int) fileinode($this->root);
        $inode = \PHP_INT_SIZE === 8 ? $inode & 0xFFFFFFFF : $inode;

        self::assertSame($inode, $this->readdirInodes($this->preopen)['..']);
        self::assertSame($inode, $this->readdirInodes($this->openDir($this->preopen, 'sub'))['..']);
    }

    public function testWalksInTimeLinearInThePathsLength(): void
    {
        // 800,000 components: quadratic, as walking was, this took hours
        $start = hrtime(true);
        $path = $this->fds->dir($this->preopen)->at(str_repeat('./', 400_000).str_repeat('sub/../', 100_000).'file', false, static fn (Location $at): string => $at->absolute());

        self::assertSame("{$this->root}/file", $path);
        self::assertLessThan(30e9, hrtime(true) - $start);
    }

    private function symlink(int $fd, string $target, string $path): void
    {
        $this->path->pathSymlink(...[...$this->str($target), $fd, ...$this->str($path)]);
    }

    private function link(string $old, string $new): void
    {
        $this->path->pathLink($this->preopen, 0, ...[...$this->str($old), $this->preopen, ...$this->str($new)]);
    }
}
