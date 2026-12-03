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
use UnWasm\Wasi\Fd\DirectoryDescriptor;
use UnWasm\Wasi\WasiError;

/**
 * A guest may not escape a preopen by replacing a directory or file it has
 * already opened with a symlink that leads out (rename or remove the name, then
 * symlink it elsewhere). The descriptor re-resolves from the preopen root on
 * every use, so the swap is caught (see {@see DirectoryDescriptor}).
 *
 *     outside/secret             the file the guest must not reach
 *     root/                      the only preopen (fd 3)
 *     root/a/b/inner.txt
 *     root/sub/                  (empty)
 */
#[CoversClass(DirectoryDescriptor::class)]
#[CoversClass(PathCalls::class)]
#[CoversClass(FdCalls::class)]
final class StaleDescriptorTest extends TestCase
{
    use GuestCalls;

    protected function setUp(): void
    {
        $this->setUpGuest();
        $fs = new Filesystem();
        $fs->dumpFile("{$this->root}/a/b/inner.txt", 'inner');
        $fs->mkdir("{$this->root}/sub");
    }

    protected function tearDown(): void
    {
        $this->tearDownGuest();
    }

    public function testStaleDirectoryDescriptorCannotReadOutside(): void
    {
        $sub = $this->openDir($this->preopen, 'sub');
        $this->swap('sub', '../outside'); // root/sub is now a symlink out

        $this->expectEscapeRefused(fn () => $this->open($sub, 'secret'));
    }

    public function testStaleDirectoryDescriptorCannotListOutside(): void
    {
        $sub = $this->openDir($this->preopen, 'sub');
        $this->swap('sub', '../outside');

        $this->expectEscapeRefused(fn () => $this->readdirInodes($sub));
    }

    public function testStaleDirectoryDescriptorCannotCreateOutside(): void
    {
        $sub = $this->openDir($this->preopen, 'sub');
        $this->swap('sub', '../outside');

        $this->expectEscapeRefused(fn () => $this->open($sub, 'planted', self::OFLAGS_CREAT));
        self::assertFileDoesNotExist("{$this->base}/outside/planted");
    }

    public function testStaleDirectoryDescriptorCannotUnlinkOutside(): void
    {
        (new Filesystem())->dumpFile("{$this->base}/outside/victim", 'x');
        $sub = $this->openDir($this->preopen, 'sub');
        $this->swap('sub', '../outside');

        $this->expectEscapeRefused(fn () => $this->path->pathUnlinkFile($sub, ...$this->str('victim')));
        self::assertFileExists("{$this->base}/outside/victim");
    }

    public function testStaleDirectoryDescriptorCannotRetimeOutside(): void
    {
        touch("{$this->base}/outside", 1_000_000_000);
        $sub = $this->openDir($this->preopen, 'sub');
        $this->swap('sub', '../outside');

        $this->expectEscapeRefused(fn () => $this->fd->fdFilestatSetTimes($sub, 0, 0, 2 | 8));
        clearstatcache();
        self::assertSame(1_000_000_000, filemtime("{$this->base}/outside"));
    }

    public function testStaleAncestorCannotEscape(): void
    {
        $b = $this->openDir($this->preopen, 'a/b');
        rename("{$this->root}/a", "{$this->root}/gone");
        (new Filesystem())->mkdir("{$this->root}/hop");
        symlink('../../outside', "{$this->root}/hop/b"); // root/hop/b -> outside
        symlink('hop', "{$this->root}/a");               // so root/a/b would be outside

        $this->expectEscapeRefused(fn () => $this->open($b, 'secret'));
    }

    public function testFileSetTimesDoesNotFollowASwappedSymlink(): void
    {
        touch("{$this->base}/outside/secret", 1_000_000_000);
        $file = $this->open($this->preopen, 'a/b/inner.txt');
        rename("{$this->root}/a/b/inner.txt", "{$this->root}/a/b/moved");
        symlink('../../../outside/secret', "{$this->root}/a/b/inner.txt"); // the opened name now leads out

        $this->expectEscapeRefused(fn () => $this->fd->fdFilestatSetTimes($file, 0, 0, 2 | 8));
        clearstatcache();
        self::assertSame(1_000_000_000, filemtime("{$this->base}/outside/secret"));
    }

    /** Replaces a name below the root with a symlink to $target. */
    private function swap(string $name, string $target): void
    {
        $path = "{$this->root}/$name";
        is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        symlink($target, $path);
    }

    /** @param \Closure(): mixed $attack */
    private function expectEscapeRefused(\Closure $attack): void
    {
        try {
            $attack();
            self::fail('the sandbox was escaped');
        } catch (WasiError $e) {
            self::assertContains($e->errno, [Errno::PERM, Errno::NOENT, Errno::NOTSUP, Errno::NOTDIR], 'refused, not escaped: '.$e->errno->name);
        }
    }
}
