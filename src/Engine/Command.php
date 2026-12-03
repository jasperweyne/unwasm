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

namespace UnWasm\Engine;

use Symfony\Component\Process\Process;

/**
 * What a command module runs with (see {@see Engine}): its command line,
 * environment, preopened directories and standard streams.
 */
final class Command
{
    /** @var array<string, string> guest path => real host directory */
    public readonly array $preopens;

    /**
     * @param list<string>          $args     the command line, program name
     *                                        first
     * @param array<string, string> $env      environment variables
     * @param array<string, string> $preopens guest path => host directory
     * @param resource|string|null  $stdin    what it reads, default: none
     * @param resource|null         $stdout   where it writes, default: none
     *                                        (discarded)
     * @param resource|null         $stderr   where it writes errors, default:
     *                                        none (discarded)
     *
     * @throws \InvalidArgumentException for an empty command line, an invalid
     *                                   variable name, a missing directory or a
     *                                   stream that is not one
     */
    public function __construct(
        public readonly array $args = ['main.wasm'],
        public readonly array $env = [],
        array $preopens = [],
        public readonly mixed $stdin = null,
        public readonly mixed $stdout = null,
        public readonly mixed $stderr = null,
    ) {
        if ([] === $args) {
            throw new \InvalidArgumentException('the command line needs a program name');
        }
        foreach ($env as $name => $value) {
            // @phpstan-ignore cast.useless (PHP keeps a numeric-string key as an int)
            $name = (string) $name;
            if ('' === $name || str_contains($name, '=') || str_contains($name, "\0") || str_contains($value, "\0")) {
                throw new \InvalidArgumentException("invalid environment variable '$name'");
            }
        }
        $real = [];
        foreach ($preopens as $guest => $host) {
            $path = realpath($host);
            if (false === $path || !is_dir($path)) {
                throw new \InvalidArgumentException("preopened directory '$host' does not exist");
            }
            // @phpstan-ignore cast.useless (PHP keeps a numeric-string key as an int)
            $real[(string) $guest] = $path;
        }
        $this->preopens = $real;
        if (!is_string($stdin) && null !== $stdin && !is_resource($stdin)) {
            throw new \InvalidArgumentException('stdin must be a stream resource or a string');
        }
        foreach (['stdout' => $stdout, 'stderr' => $stderr] as $name => $stream) {
            if (null !== $stream && !is_resource($stream)) {
                throw new \InvalidArgumentException("$name must be a stream resource");
            }
        }
    }

    /**
     * Runs a process with these standard streams (its command line, environment
     * and directories are the caller's): its exit status.
     */
    public function run(Process $process): int
    {
        $process->setInput($this->stdin);

        return $process->run(function (string $type, string $data): void {
            $stream = Process::ERR === $type ? $this->stderr : $this->stdout;
            if (null !== $stream) {
                fwrite($stream, $data);
            }
        });
    }

    /** @return resource|null stdin as a stream, if any */
    public function stdinStream(): mixed
    {
        if (!is_string($this->stdin)) {
            return $this->stdin;
        }
        $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('cannot open a memory stream');
        fwrite($stream, $this->stdin);
        rewind($stream);

        return $stream;
    }
}
