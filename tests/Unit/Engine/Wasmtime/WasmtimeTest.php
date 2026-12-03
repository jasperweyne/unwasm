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

namespace UnWasm\Tests\Unit\Engine\Wasmtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Engine\Wasmtime\Wasmtime;
use UnWasm\Workspace;

#[CoversClass(Wasmtime::class)]
final class WasmtimeTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/unwasm-wasmtime-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** @return iterable<string, array{string, string, bool, ?string}> */
    public static function platforms(): iterable
    {
        yield 'Linux x86-64' => ['Linux', 'x86_64', false, 'x86_64-linux'];
        yield 'Linux x86-64, musl' => ['Linux', 'x86_64', true, 'x86_64-musl'];
        yield 'Linux i686' => ['Linux', 'i686', false, 'i686-linux'];
        yield 'Linux ARMv7' => ['Linux', 'armv7l', false, 'armv7-linux'];
        yield 'Linux i686, musl (no build)' => ['Linux', 'i686', true, null];
        yield 'macOS ARM' => ['Darwin', 'arm64', false, 'aarch64-macos'];
        yield 'Windows x64' => ['Windows', 'AMD64', false, 'x86_64-windows'];
        yield 'FreeBSD (no build)' => ['BSD', 'amd64', false, null];
        yield 'MIPS (no build)' => ['Linux', 'mips', false, null];
    }

    #[DataProvider('platforms')]
    public function testNamesThePlatformOfReleaseBuilds(string $os, string $machine, bool $musl, ?string $platform): void
    {
        self::assertSame($platform, Wasmtime::platform($os, $machine, $musl));
    }

    public function testTakesTheHighestStableReleaseWithAVerifiableBuild(): void
    {
        $digest = str_repeat('ab', 32);
        $build = static fn (string $version, string $platform = 'x86_64-linux', ?string $digest = null): array => [
            'name' => "wasmtime-v$version-$platform.".(str_ends_with($platform, '-windows') ? 'zip' : 'tar.xz'),
            'browser_download_url' => "https://example.test/$version/$platform",
            'digest' => $digest,
        ];
        $release = static fn (string $tag, array $assets, bool $prerelease = false, bool $draft = false): array => ['tag_name' => $tag, 'prerelease' => $prerelease, 'draft' => $draft, 'assets' => $assets];
        $releases = [
            $release('v48.0.11', [$build('48.0.11', digest: "sha256:$digest")]), // patches of older lines come out after newer releases
            $release('v50.0.3', [
                ['name' => 'wasmtime-v50.0.3-x86_64-linux.tar.xz.asc', 'browser_download_url' => 'https://example.test/asc', 'digest' => "sha256:$digest"],
                $build('50.0.3', digest: 'sha256:'.strtoupper($digest)),
                $build('50.0.3', 'x86_64-windows'),
            ]),
            $release('v49.0.0', [$build('49.0.0', digest: "sha256:$digest")]),
            $release('v51.0.0', [$build('51.0.0', digest: "sha256:$digest")], prerelease: true),
            $release('v52.0.0', [$build('52.0.0', digest: "sha256:$digest")], draft: true),
            $release('dev', [$build('dev', digest: "sha256:$digest")]),
            'not a release',
        ];

        self::assertSame(['50.0.3', 'wasmtime-v50.0.3-x86_64-linux.tar.xz', 'https://example.test/50.0.3/x86_64-linux', $digest], Wasmtime::build($releases, 'x86_64-linux'));
        self::assertNull(Wasmtime::build($releases, 'x86_64-windows'), 'no digest: not verifiable');
        self::assertNull(Wasmtime::build($releases, 'aarch64-linux'), 'no build');
        self::assertNull(Wasmtime::build([], 'x86_64-linux'));
    }

    public function testTakesAnInstalledReleaseOnlyFromAPrivateDirectory(): void
    {
        $binary = $this->fakeRelease('50.0.3');

        chmod($this->directory, 0o755);
        self::assertNotSame($binary, Wasmtime::find(new Workspace($this->directory))?->path, 'a directory others can write to is ignored');

        chmod($this->directory, 0o700);
        self::assertSame($binary, Wasmtime::find(new Workspace($this->directory))?->path);
    }

    public function testTakesTheNewestInstalledReleaseUnlessOneIsPinned(): void
    {
        $old = $this->fakeRelease('9.0.4');
        $new = $this->fakeRelease('10.0.0');
        chmod($this->directory, 0o700);

        self::assertSame($new, Wasmtime::find(new Workspace($this->directory))?->path);
        self::assertSame($old, Wasmtime::find(new Workspace($this->directory), '9.0.4')?->path);
        self::assertNull(Wasmtime::find(new Workspace($this->directory), '11.0.0'), 'a pinned version is not taken from the PATH');
    }

    /** A fake binary of an installed release for this host. */
    private function fakeRelease(string $version): string
    {
        $platform = Wasmtime::hostPlatform();
        if (null === $platform || \PHP_OS_FAMILY === 'Windows' || false !== getenv('UNWASM_WASMTIME')) {
            self::markTestSkipped('needs a Linux or macOS host with a Wasmtime build, without $UNWASM_WASMTIME');
        }
        $binary = "{$this->directory}/wasmtime/wasmtime-v$version-$platform/wasmtime";
        (new Filesystem())->dumpFile($binary, "#!/bin/sh\n");
        chmod($binary, 0o755);

        return $binary;
    }
}
