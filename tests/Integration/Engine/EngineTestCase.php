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

namespace UnWasm\Tests\Integration\Engine;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use UnWasm\Compiler\CompileException;
use UnWasm\Engine\Command;
use UnWasm\Engine\Engine;

/**
 * What every engine must give alike (see {@see Engine}): the same command
 * modules (tests/Wasi/fixtures), the same exit statuses and output.
 */
abstract class EngineTestCase extends TestCase
{
    public const FIXTURES = __DIR__.'/../../Wasi/fixtures';

    abstract protected function engine(): Engine;

    /** A module as the engine takes it: the text format by default. */
    protected function module(string $wat): string
    {
        return $wat;
    }

    public function testRunsACommand(): void
    {
        [$status, $stdout] = $this->runFixture('basics.wat', new Command(['basics'], preopens: ['/' => self::FIXTURES], stdout: self::memory()));

        self::assertSame(7, $status);
        self::assertSame("hello\n", $stdout);
    }

    public function testPassesStdinTheCommandLineAndTheEnvironment(): void
    {
        [$status, $stdout] = $this->runFixture('echo.wat', new Command(['echo', 'a b', ''], ['NAME' => 'value=1'], stdin: "input\n", stdout: self::memory()));

        self::assertSame(0, $status);
        self::assertSame("input\necho\0a b\0\0NAME=value=1\0", $stdout);
    }

    public function testTakesStdinFromAStream(): void
    {
        $stdin = self::memory();
        fwrite($stdin, str_repeat('x', 100000));
        rewind($stdin);

        [, $stdout] = $this->runFixture('echo.wat', new Command(['echo'], stdin: $stdin, stdout: self::memory()));

        self::assertSame(str_repeat('x', 100000)."echo\0", $stdout);
    }

    public function testEndsWithOneForAnExitStatusOutside0To125(): void
    {
        // proc_exit(-1)
        [$status, , $stderr] = $this->runFixture('exit.wat', new Command(stderr: self::memory()));

        self::assertSame(1, $status);
        self::assertStringContainsString('invalid exit status', $stderr);
    }

    public function testEndsWithTheAbortStatusForATrap(): void
    {
        [$status, , $stderr] = $this->runFixture('trap.wat', new Command(stderr: self::memory()));

        self::assertSame(Engine::ABORT_STATUS, $status);
        self::assertStringContainsString('unreachable', $stderr);
    }

    public function testEndsWithOneForAModuleThatCannotBeInstantiated(): void
    {
        [$status, , $stderr] = $this->runFixture('import.wat', new Command(stderr: self::memory()));

        self::assertSame(1, $status);
        self::assertStringContainsString('unknown import', $stderr);
    }

    public function testLetsTheModuleChangeAPreopenedDirectory(): void
    {
        $dir = sys_get_temp_dir().'/unwasm-engine-'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($dir);
        try {
            [$status] = $this->runFixture('mkdir.wat', new Command(['mkdir'], preopens: ['/' => $dir]));

            self::assertSame(0, $status);
            self::assertDirectoryExists("$dir/made");
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    /** The threads proposal: atomic instructions on a shared memory. */
    public function testRunsAtomics(): void
    {
        [$status, , $stderr] = $this->runFixture('atomics.wat', new Command(stderr: self::memory()));

        self::assertSame(52, $status, $stderr);
    }

    /** wasi-threads: ten threads add to a sum, which is the exit status. */
    public function testRunsThreads(): void
    {
        [$status, , $stderr] = $this->runFixture('threads.wat', new Command(stderr: self::memory()));

        self::assertSame(55, $status, $stderr);
    }

    public function testThrowsForAModuleThatDoesNotCompile(): void
    {
        $this->expectException(CompileException::class);
        $this->engine()->run($this->module('(module (func (result i32)))'), new Command(stderr: self::memory()));
    }

    /**
     * Runs a fixture: the status, stdout and stderr (memory streams).
     *
     * @return array{int, string, string}
     */
    private function runFixture(string $fixture, Command $command): array
    {
        $status = $this->engine()->run($this->module((string) file_get_contents(self::FIXTURES."/$fixture")), $command);
        $read = static function (mixed $stream): string {
            if (!is_resource($stream)) {
                return '';
            }
            rewind($stream);

            return (string) stream_get_contents($stream);
        };

        return [$status, $read($command->stdout), $read($command->stderr)];
    }

    /** @return resource */
    private static function memory(): mixed
    {
        return fopen('php://memory', 'w+') ?: self::fail('cannot open a memory stream');
    }
}
