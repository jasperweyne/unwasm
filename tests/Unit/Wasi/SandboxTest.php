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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\DirectoryDescriptor;
use UnWasm\Wasi\Fd\Location;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\WasiError;

/**
 * Path resolution inside a preopened directory: the WASI sandbox. The tree:
 *
 *     outside/secret
 *     root/dir/file
 *     root/file
 *     root/inner -> dir          root/up -> ../outside
 *     root/abs -> /              root/loop -> loop
 *     root/dangling -> missing   root/via-up -> dir/../../outside
 */
#[CoversClass(DirectoryDescriptor::class)]
final class SandboxTest extends TestCase
{
    private static string $base;
    private static string $root;

    public static function setUpBeforeClass(): void
    {
        $filesystem = new Filesystem();
        $base = sys_get_temp_dir().'/unwasm-sandbox-'.bin2hex(random_bytes(4));
        $filesystem->dumpFile("$base/outside/secret", 'secret');
        $filesystem->dumpFile("$base/root/dir/file", 'file');
        $filesystem->dumpFile("$base/root/file", 'file');
        self::$base = (string) realpath($base);
        self::$root = self::$base.'/root';
        $links = ['inner' => 'dir', 'up' => '../outside', 'abs' => '/', 'loop' => 'loop', 'dangling' => 'missing', 'via-up' => 'dir/../../outside'];
        foreach ($links as $link => $target) {
            if (!@symlink($target, self::$root."/$link")) {
                self::markTestSkipped('symlinks cannot be created here');
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$base);
    }

    /** @return iterable<string, array{string, bool, string, bool}> */
    public static function resolvable(): iterable
    {
        yield 'file' => ['file', false, 'file', false];
        yield 'nested file' => ['dir/file', false, 'dir/file', false];
        yield 'the directory itself' => ['.', false, '', false];
        yield 'dot components' => ['./dir/./file', false, 'dir/file', false];
        yield 'dot-dot inside' => ['dir/../file', false, 'file', false];
        yield 'trailing slash' => ['dir/', false, 'dir', true];
        yield 'new last component' => ['dir/new', false, 'dir/new', false];
        yield 'symlink in the middle' => ['inner/file', false, 'dir/file', false];
        yield 'last symlink, not followed' => ['inner', false, 'inner', false];
        yield 'last symlink, followed' => ['inner', true, 'dir', false];
        yield 'last symlink with a slash' => ['inner/', false, 'dir', true];
        yield 'escaping symlink, not followed' => ['up', false, 'up', false];
        yield 'absolute symlink, not followed' => ['abs', false, 'abs', false];
        yield 'dangling symlink, followed' => ['dangling', true, 'missing', false];
    }

    #[DataProvider('resolvable')]
    public function testResolves(string $path, bool $follow, string $host, bool $slash): void
    {
        $expected = '' === $host ? self::$root : self::$root."/$host";
        self::assertSame([$expected, $slash], self::resolve($path, $follow));
    }

    /** @return iterable<string, array{string, bool, Errno}> */
    public static function refused(): iterable
    {
        yield 'empty' => ['', false, Errno::NOENT];
        yield 'absolute' => ['/etc/passwd', false, Errno::PERM];
        yield 'dot-dot' => ['..', false, Errno::PERM];
        yield 'dot-dot below the root' => ['dir/../../outside/secret', false, Errno::PERM];
        yield 'escaping symlink' => ['up/secret', false, Errno::PERM];
        yield 'escaping symlink, followed' => ['up', true, Errno::PERM];
        yield 'symlink escaping through dot-dot' => ['via-up/secret', false, Errno::PERM];
        yield 'absolute symlink, followed' => ['abs', true, Errno::PERM];
        yield 'absolute symlink in the middle' => ['abs/etc', false, Errno::PERM];
        yield 'symlink loop' => ['loop', true, Errno::LOOP];
        yield 'missing directory' => ['missing/file', false, Errno::NOENT];
        yield 'file as a directory' => ['file/x', false, Errno::NOTDIR];
    }

    #[DataProvider('refused')]
    public function testRefuses(string $path, bool $follow, Errno $errno): void
    {
        try {
            self::resolve($path, $follow);
            self::fail("'$path' resolved");
        } catch (WasiError $e) {
            self::assertSame($errno, $e->errno);
        }
    }

    /**
     * @return array{string, bool} the host path a guest path leads to, and
     *                             whether it ends in a separator
     */
    private static function resolve(string $path, bool $follow): array
    {
        $preopen = new DirectoryDescriptor(self::$root, '', '/', Rights::DIRECTORY, Rights::ALL);

        return $preopen->at($path, $follow, static fn (Location $at): array => [$at->absolute(), $at->slash]);
    }
}
