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
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\HostPath;
use UnWasm\Wasi\Fd\Walk;
use UnWasm\Wasi\WasiError;

/**
 * Guest paths on Windows hosts: `\` separates too, `C:` and `\` prefixes are
 * absolute, and host paths take the `\\?\` prefix, so Windows takes each
 * component literally (`.. `, `nul`, `a.`) instead of normalising it. The rules
 * are tested here for both kinds of host, wherever this runs.
 */
#[CoversClass(HostPath::class)]
#[CoversClass(Walk::class)]
final class HostPathTest extends TestCase
{
    /** @return iterable<string, array{string, bool, list<string>}> */
    public static function splits(): iterable
    {
        yield 'posix' => ['a/b//c/', false, ['a', 'b', '', 'c', '']];
        yield 'posix, a backslash is a character' => ['..\\..\\x', false, ['..\\..\\x']];
        yield 'windows, both separate' => ['a\\b/c', true, ['a', 'b', 'c']];
        yield 'windows, dot-dot with backslashes' => ['..\\..\\x', true, ['..', '..', 'x']];
    }

    /** @param list<string> $components */
    #[DataProvider('splits')]
    public function testSplits(string $path, bool $windows, array $components): void
    {
        self::assertSame($components, HostPath::split($path, $windows));
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function absolutes(): iterable
    {
        yield 'posix root' => ['/etc', false, true];
        yield 'posix, a drive letter is a name' => ['C:x', false, false];
        yield 'posix, a backslash is a name' => ['\\x', false, false];
        yield 'posix relative' => ['a/b', false, false];
        yield 'windows slash' => ['/x', true, true];
        yield 'windows backslash' => ['\\x', true, true];
        yield 'windows UNC' => ['\\\\server\\share', true, true];
        yield 'windows drive' => ['C:\\x', true, true];
        yield 'windows drive-relative' => ['c:x', true, true];
        yield 'windows relative' => ['a\\b', true, false];
    }

    #[DataProvider('absolutes')]
    public function testTellsAbsolutePaths(string $path, bool $windows, bool $absolute): void
    {
        self::assertSame($absolute, HostPath::isAbsolute($path, $windows));
    }

    public function testJoinsPosixPaths(): void
    {
        self::assertSame('/srv/root/a/b', HostPath::join('/srv/root', ['a', 'b'], false));
        self::assertSame('/srv/root', HostPath::join('/srv/root', [], false));
        self::assertSame('/a', HostPath::join('/', ['a'], false));
    }

    public function testJoinsWindowsPathsForLiteralComponents(): void
    {
        // device names and trailing dots or spaces stay names under \\?\
        self::assertSame('\\\\?\\C:\\root\\nul\\.. \\a.', HostPath::join('C:\\root', ['nul', '.. ', 'a.'], true));
        self::assertSame('\\\\?\\C:\\root', HostPath::join('C:/root', [], true));
        self::assertSame('\\\\?\\UNC\\server\\share\\x', HostPath::join('\\\\server\\share', ['x'], true));
        self::assertSame('\\\\?\\C:\\root\\x', HostPath::join('\\\\?\\C:\\root', ['x'], true));
    }

    public function testEndsInASeparator(): void
    {
        self::assertTrue((new Walk(sys_get_temp_dir(), false, false))->walk('a/', false)->slash);
        self::assertFalse((new Walk(sys_get_temp_dir(), false, false))->walk('a\\', false)->slash);
        self::assertTrue((new Walk(sys_get_temp_dir(), false, true))->walk('a\\', false)->slash);
    }

    public function testAWindowsWalkDoesNotClimbThroughBackslashes(): void
    {
        $walk = new Walk(sys_get_temp_dir(), false, true);
        try {
            $walk->walk('..\\..\\secret', false);
            self::fail('the walk climbed above its root');
        } catch (WasiError $e) {
            self::assertSame(Errno::PERM, $e->errno);
        }
    }
}
