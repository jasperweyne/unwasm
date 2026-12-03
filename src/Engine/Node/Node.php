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

namespace UnWasm\Engine\Node;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use UnWasm\Compiler\CompileException;
use UnWasm\Workspace;

/**
 * A Node.js binary, which runs modules in V8 with its WASI (`node:wasi`)
 * through the driver script next to this file (driver.mjs). Nothing is
 * downloaded: Node.js is used where it is installed.
 *
 * Modules are validated once and kept in the workspace (node/), by content; the
 * version is kept in its values, by the binary's path.
 */
final class Node
{
    /**
     * The oldest major version: the first with multi-memory on by default (V8
     * 12.4).
     */
    public const MINIMUM_VERSION = 22;

    private const DRIVER = __DIR__.'/driver.mjs';

    private ?string $version = null;

    /** @throws \InvalidArgumentException for a workspace without a directory */
    public function __construct(
        public readonly string $path,
        public readonly Workspace $workspace,
    ) {
        if (null === $workspace->path) {
            throw new \InvalidArgumentException('Node.js needs a workspace with a directory');
        }
    }

    /**
     * The binary named by $UNWASM_NODE, else `node` (or `nodejs`) on the PATH:
     * the first of them that is new enough. Null when there is none, processes
     * cannot be started or the workspace has no directory.
     */
    public static function find(Workspace $workspace = new Workspace()): ?self
    {
        if (null === $workspace->path || !function_exists('proc_open')) {
            return null;
        }
        $finder = new ExecutableFinder();
        foreach ([getenv('UNWASM_NODE') ?: null, $finder->find('node'), $finder->find('nodejs')] as $path) {
            if (null === $path || !is_file($path) || !is_executable($path)) {
                continue;
            }
            $node = new self($path, $workspace);
            if ((int) $node->version() >= self::MINIMUM_VERSION) {
                return $node;
            }
        }

        return null;
    }

    /**
     * The version, as `node --version` gives it without the "v" ("26.8.1"),
     * kept; "" when it does not run (not kept).
     */
    public function version(): string
    {
        try {
            return $this->version ??= $this->workspace->value('node.version.'.hash('xxh128', $this->path), function (): string {
                $process = new Process([$this->path, '--version']);

                return 0 === $process->run() ? ltrim(trim($process->getOutput()), 'v') : throw new \RuntimeException('it does not run');
            });
        } catch (\RuntimeException) {
            return '';
        }
    }

    /**
     * The command line of the driver.
     *
     * @param list<string> $args the mode and its arguments (see driver.mjs)
     *
     * @return list<string>
     */
    public function command(array $args): array
    {
        // --no-warnings: node:wasi warns that it is experimental, on stderr
        return [$this->path, '--no-warnings', self::DRIVER, ...$args];
    }

    /** @param list<string> $args the mode and its arguments (see driver.mjs) */
    public function process(array $args): Process
    {
        return new Process($this->command($args), timeout: null);
    }

    /**
     * A module (binary format), validated: the path of its file, kept by
     * content.
     *
     * @throws CompileException when it is not in the binary format, or does not
     *                          compile
     */
    public function module(string $wasm): string
    {
        if (!str_starts_with($wasm, "\0asm")) {
            throw new CompileException('Node.js runs modules in the binary format only');
        }

        return $this->workspace->file('node/modules/'.hash('xxh128', $wasm).'.wasm', function (string $tmp) use ($wasm): void {
            (new Filesystem())->dumpFile($tmp, $wasm);
            $process = $this->process(['validate', $tmp]);
            if (0 !== $process->run()) {
                throw new CompileException(trim($process->getErrorOutput()));
            }
        });
    }
}
