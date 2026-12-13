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

namespace UnWasm\Compiler\Build;

use UnWasm\Engine\Command;
use UnWasm\Engine\Node\Node;
use UnWasm\Engine\NodeEngine;
use UnWasm\Workspace;

/** The WASI build, run in Node.js (NodeEngine). */
final class NodeAppBuild implements CompilerBuild
{
    private ?string $bytes = null;

    public function __construct(
        private readonly Node $node,
        public readonly string $module,
    ) {
    }

    /** The WASI build in var/selfhost/. */
    public static function defaultModule(): string
    {
        return dirname(__DIR__, 3).'/var/selfhost/compiler-wasi.wasm';
    }

    /**
     * The WASI build run in a Node.js that is installed (see
     * {@see Node::find()}); null when either is missing.
     */
    public static function find(Workspace $workspace = new Workspace()): ?self
    {
        $module = self::defaultModule();
        $node = is_file($module) ? Node::find($workspace) : null;

        return null !== $node ? new self($node, $module) : null;
    }

    public function run(array $args, string $input): string
    {
        $stdout = fopen('php://memory', 'w+') ?: throw new \RuntimeException('cannot open a memory stream');
        $stderr = fopen('php://memory', 'w+') ?: throw new \RuntimeException('cannot open a memory stream');
        $this->bytes ??= (string) file_get_contents($this->module);
        $status = (new NodeEngine($this->node))->run($this->bytes, new Command(['unwasm', ...NativeBuild::commandLine($args)], stdin: $input, stdout: $stdout, stderr: $stderr));
        rewind($stdout);
        rewind($stderr);

        return NativeBuild::output($status, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr));
    }

    public function version(): string
    {
        return BuildVersion::of($this, $this->module, $this->node->workspace);
    }
}
