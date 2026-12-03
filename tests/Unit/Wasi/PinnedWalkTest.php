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
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\DirectoryDescriptor;
use UnWasm\Wasi\Fd\Location;
use UnWasm\Wasi\Fd\Walk;

/**
 * Something else working on the preopen at the same time (another instance of
 * the guest, say) may replace a directory the walk went through with a symlink
 * leading out, between the walk and the operation. The walk holds the directory
 * it reached, so the operation still happens there. Each test makes that swap
 * inside the at() callback, where the operation runs:
 *
 *     outside/victim             what the swap would lead to
 *     root/a/victim              root/a becomes a symlink to ../outside
 */
#[CoversClass(DirectoryDescriptor::class)]
#[CoversClass(Walk::class)]
#[CoversClass(Location::class)]
final class PinnedWalkTest extends TestCase
{
    use GuestCalls;

    protected function setUp(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows walks absolute paths, without holding directories');
        }
        $this->setUpGuest();
        $fs = new Filesystem();
        $fs->dumpFile("{$this->root}/a/victim", 'inside');
        $fs->dumpFile("{$this->base}/outside/victim", 'outside');
    }

    protected function tearDown(): void
    {
        $this->tearDownGuest();
    }

    public function testUnlinksInTheDirectoryItWalkedTo(): void
    {
        $this->at('a/victim', function (Location $at): void {
            $this->swap();
            unlink($at->target());
        });

        self::assertFileExists("{$this->base}/outside/victim");
        self::assertFileDoesNotExist("{$this->root}/moved/victim");
    }

    public function testRenamesInTheDirectoryItWalkedTo(): void
    {
        $this->at('a/victim', function (Location $at): void {
            $this->swap();
            rename($at->target(), 'renamed');
        });

        self::assertFileExists("{$this->base}/outside/victim");
        self::assertFileExists("{$this->root}/moved/renamed");
    }

    public function testMakesDirectoriesInTheDirectoryItWalkedTo(): void
    {
        $this->at('a/made', function (Location $at): void {
            $this->swap();
            mkdir($at->target());
        });

        self::assertDirectoryDoesNotExist("{$this->base}/outside/made");
        self::assertDirectoryExists("{$this->root}/moved/made");
    }

    public function testCreatesFilesInTheDirectoryItWalkedTo(): void
    {
        $this->at('a/new', function (Location $at): void {
            $this->swap();
            $stream = $at->create();
            fwrite($stream, 'data');
            fclose($stream);
        });

        self::assertFileDoesNotExist("{$this->base}/outside/new");
        self::assertSame('data', file_get_contents("{$this->root}/moved/new"));
        self::assertSame([], glob("{$this->root}/.unwasm-*"), 'the staged file is gone');
    }

    public function testOpensOnlyTheFileItWalkedTo(): void
    {
        // PHP opens by absolute path, expanded from the working directory's
        // path as it is now: the directory the walk holds, moved
        $this->at('a/victim', function (Location $at): void {
            $this->swap();
            self::assertSame('inside', stream_get_contents($at->open('r')));
        });
    }

    public function testRestoresTheWorkingDirectory(): void
    {
        $cwd = getcwd();
        $this->at('a/victim', static fn () => null);
        self::assertSame($cwd, getcwd());

        $this->expectErrno(Errno::NOENT, fn () => $this->at('a/missing/x', static fn () => null));
        self::assertSame($cwd, getcwd(), 'also when the walk fails');
    }

    /** @param \Closure(Location): mixed $fn */
    private function at(string $path, \Closure $fn): void
    {
        $this->fds->dir($this->preopen)->at($path, false, $fn);
    }

    /**
     * Replaces root/a with a symlink leading out, keeping the directory as
     * root/moved.
     */
    private function swap(): void
    {
        rename("{$this->root}/a", "{$this->root}/moved");
        symlink('../outside', "{$this->root}/a");
    }
}
