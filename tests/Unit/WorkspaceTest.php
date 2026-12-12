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

namespace UnWasm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use UnWasm\Workspace;

#[CoversClass(Workspace::class)]
final class WorkspaceTest extends TestCase
{
    private string $path;

    private string $suffix = '';

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/unwasm-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->path);
    }

    public function testKeepsClassesAsFilesInTheDirectory(): void
    {
        $this->roundTrip(new Workspace($this->path));

        // written atomically: no temporary files are left behind
        self::assertSame(["{$this->path}/code/UnWasm.Tests.Unit.Stored{$this->suffix}/Stored{$this->suffix}.php"], glob("{$this->path}/code/*/*") ?: []);
    }

    public function testKeepsTheFilesAClassLoadsNextToIt(): void
    {
        $workspace = new Workspace($this->path);
        $suffix = bin2hex(random_bytes(4));
        $class = "UnWasm\\Tests\\Unit\\Loads$suffix";
        $workspace->storeClass($class, "<?php\n\nnamespace UnWasm\\Tests\\Unit;\n\nrequire __DIR__.'/Loaded.php';\n\nfinal class Loads$suffix {}\n", [
            'Loaded.php' => "<?php\n\nnamespace UnWasm\\Tests\\Unit;\n\nfinal class Loaded$suffix {}\n",
        ]);

        self::assertTrue($workspace->loadClass($class));
        self::assertTrue(class_exists("UnWasm\\Tests\\Unit\\Loaded$suffix", false));
    }

    public function testLoadsTheFilesWithTheClassWithoutADirectory(): void
    {
        $workspace = Workspace::memory();
        $suffix = bin2hex(random_bytes(4));
        $class = "UnWasm\\Tests\\Unit\\Base$suffix";
        // after the class: they may extend it
        $workspace->storeClass($class, "<?php\n\nnamespace UnWasm\\Tests\\Unit;\n\nclass Base$suffix {}\n", [
            'Extends.php' => "<?php\n\nnamespace UnWasm\\Tests\\Unit;\n\nfinal class Extends$suffix extends Base$suffix {}\n",
        ]);

        self::assertTrue($workspace->loadClass($class));
        self::assertTrue(class_exists("UnWasm\\Tests\\Unit\\Extends$suffix", false));
    }

    public function testKeepsClassesInTheCacheWithoutADirectory(): void
    {
        $items = new ArrayAdapter();
        $this->roundTrip(new Workspace(new Psr16Cache($items)));

        self::assertSame(["unwasm.code.UnWasm.Tests.Unit.Stored{$this->suffix}"], array_keys($items->getValues()));
    }

    public function testKeepsClassesInMemory(): void
    {
        $workspace = Workspace::memory();
        $this->roundTrip($workspace);

        self::assertNull($workspace->path);
        self::assertTrue($workspace->values()->has("unwasm.code.UnWasm.Tests.Unit.Stored{$this->suffix}"));
    }

    public function testDefaultsToADirectoryInTheSystemsTemporaryDirectory(): void
    {
        mkdir($this->path, 0o700);

        $path = $this->defaultPath();
        self::assertStringStartsWith("{$this->path}/unwasm-", $path);
        self::assertDirectoryExists($path, 'created, to know it can be');
        if (\PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o700, fileperms($path) & 0o777);
        }
    }

    public function testDefaultsToThePackageWhereTheTemporaryDirectoryCannotBeWritten(): void
    {
        if (\PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && 0 === posix_geteuid())) {
            self::markTestSkipped('permissions do not keep this user out here');
        }
        mkdir($this->path, 0o500);
        try {
            // in CI, a checkout without var/ (git ignores it)
            $path = $this->defaultPath();
            self::assertStringStartsWith(dirname(__DIR__, 2).'/var/work-', $path);
            self::assertDirectoryExists($path);
        } finally {
            chmod($this->path, 0o700);
        }
    }

    public function testDefaultsToMemoryWhereOpenBasedirLeavesOutBoth(): void
    {
        $root = dirname(__DIR__, 2);
        // only the code: not var/, nor the temporary directory; a probe that
        // warns would print to the output
        $code = implode(\PATH_SEPARATOR, ["$root/vendor", "$root/src", "$root/lib"]);

        self::assertSame('', $this->defaultPath(['-d', "open_basedir=$code", '-d', 'display_errors=stdout']));
    }

    public function testMakesAFileOnceAtomically(): void
    {
        $workspace = new Workspace($this->path);
        $made = 0;
        $make = static function (string $tmp) use (&$made): void {
            ++$made;
            file_put_contents($tmp, 'content');
        };

        $file = $workspace->file('a/b.txt', $make);
        self::assertSame("{$this->path}/a/b.txt", $file);
        self::assertSame($file, $workspace->file('a/b.txt', $make));
        self::assertSame(1, $made);
        self::assertSame('content', file_get_contents($file));
        self::assertSame([$file], glob("{$this->path}/a/*") ?: [], 'no temporary files left behind');
        if (\PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o700, fileperms($this->path) & 0o777);
        }
    }

    public function testRemovesAFileThatFailedToBeMade(): void
    {
        $workspace = new Workspace($this->path);
        try {
            $workspace->file('a/b.txt', static function (string $tmp): void {
                file_put_contents($tmp, 'part');

                throw new \RuntimeException('failed');
            });
            self::fail('no exception');
        } catch (\RuntimeException $e) {
            self::assertSame('failed', $e->getMessage());
        }

        self::assertSame([], glob("{$this->path}/a/*") ?: []);
    }

    public function testHasNoFilesWithACache(): void
    {
        $this->expectException(\LogicException::class);
        Workspace::memory()->file('a.txt', static function (string $tmp): void {});
    }

    public function testKeepsValuesInTheDirectory(): void
    {
        $made = 0;
        $make = static function () use (&$made): string {
            ++$made;

            return 'value';
        };

        self::assertSame('value', (new Workspace($this->path))->value('key', $make));
        self::assertSame('value', (new Workspace($this->path))->value('key', $make), 'kept for the next process');
        self::assertSame(1, $made);
        self::assertDirectoryExists("{$this->path}/values");
    }

    public function testMakesNothingUntilItIsUsed(): void
    {
        new Workspace($this->path);

        self::assertDirectoryDoesNotExist($this->path);
    }

    /**
     * The path of `new Workspace()` in a PHP process whose temporary directory
     * is $this->path ('' for none).
     *
     * @param list<string> $options more options for PHP
     */
    private function defaultPath(array $options = []): string
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('processes cannot be started');
        }
        $php = (new PhpExecutableFinder())->find(false) ?: self::fail('no PHP binary');
        $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
        $process = new Process([$php, '-d', "sys_temp_dir={$this->path}", ...$options, '-r', "require '$autoload'; echo (new UnWasm\\Workspace())->path;"]);
        self::assertSame(0, $process->run(), $process->getErrorOutput());

        return $process->getOutput();
    }

    private function roundTrip(Workspace $workspace): void
    {
        $this->suffix = bin2hex(random_bytes(4));
        $class = 'UnWasm\\Tests\\Unit\\Stored'.$this->suffix;
        self::assertFalse($workspace->loadClass($class));
        $workspace->storeClass($class, "<?php\n\nnamespace UnWasm\\Tests\\Unit;\n\nfinal class Stored{$this->suffix} {}\n");
        self::assertTrue($workspace->loadClass($class));
        self::assertTrue(class_exists($class, false));
    }
}
