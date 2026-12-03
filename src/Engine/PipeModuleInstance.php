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

use UnWasm\Runtime\Exception\Trap;
use UnWasm\Wasi\ProcExit;

/**
 * An instance served by a process: the base of the engines that run a module
 * outside PHP, and of any other runtime that can link three modules and run a
 * WASI command: the module ("lib"), the thunks module and the driver (see
 * PipeModules). A subclass gives the command line of a process that links and
 * runs them.
 *
 * The driver is the same in every runtime, so the protocol (see pipe-driver.wat)
 * is too. One process serves every call; a trap ends it, with
 * `wasm trap: message` on its standard error, as does `proc_exit` (a ProcExit
 * with the process's exit status), and the next call starts a fresh instance.
 * The module gets the command line, environment and preopened directories of a
 * Command (one WASI context for all three modules). Its memories must be 32-bit,
 * as the protocol's offsets are.
 *
 * Of the CLI runtimes, only Wasmtime can preload modules next to a command.
 * Others (wasmi, WasmEdge, Wasmer) would need the driver merged into the module,
 * a rewrite of its function indices, which waits until more of them support
 * multi-memory. Wasmtime in-process through FFI is no option either: the FFI
 * extension is often off, and CLI-only by default.
 *
 * TODO: let the module import PHP functions, as requests from the process that
 * PHP answers on its standard input.
 */
abstract class PipeModuleInstance implements ModuleInstance
{
    /** See PipeModules::thunks(). */
    protected readonly string $thunks;

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> stdin, stdout, stderr */
    private array $pipes = [];

    /**
     * @param array<string, array{list<string>, list<string>}> $functions the
     *                                                                    functions PHP calls: name => [parameter types, result types], of
     *                                                                    i32, i64, f32 and f64
     * @param list<string>                                     $memories  the memories PHP reads and writes, by export name
     * @param Command                                          $command   the module's WASI: command line, environment and directories
     *
     * @throws \InvalidArgumentException for another type, too many parameters
     *                                   or results, a memory named twice, or
     *                                   standard streams
     */
    public function __construct(
        private readonly array $functions,
        private readonly array $memories = ['memory'],
        protected readonly Command $command = new Command(),
    ) {
        if (count(array_unique($memories)) !== count($memories)) {
            throw new \InvalidArgumentException('a memory is declared twice');
        }
        if (null !== $command->stdin || null !== $command->stdout || null !== $command->stderr) {
            throw new \InvalidArgumentException("an instance in a process has no standard streams: they carry PHP's requests");
        }
        $this->thunks = PipeModules::thunks($functions, $memories);
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function call(string $function, int|float ...$args): array
    {
        $index = array_search($function, array_keys($this->functions), true);
        if (false === $index) {
            throw new \InvalidArgumentException("'$function' is not a declared function");
        }
        [$params, $results] = $this->functions[$function];
        $args = array_values($args);
        if (count($args) !== count($params)) {
            throw new \InvalidArgumentException(sprintf("'%s' takes %d arguments, not %d", $function, count($params), count($args)));
        }
        $request = pack('CVVV', 0, $index, count($params) | count($results) << 16, 0);
        foreach ($params as $i => $type) {
            $request .= self::encode($type, $args[$i]);
        }
        $answer = $this->request($request, 1 + 8 * count($results));
        $values = [];
        foreach ($results as $i => $type) {
            $values[] = self::decode($type, substr($answer, 1 + 8 * $i, 8));
        }

        return $values;
    }

    public function exitCode(): ?int
    {
        return null;
    }

    public function read(int $offset, int $length, string $memory = 'memory'): string
    {
        $index = $this->memory($memory);
        self::checkRange($offset, $length);

        return 0 === $length ? '' : $this->request(pack('CVVV', 2, $offset, $length, $index), $length);
    }

    public function write(int $offset, string $bytes, string $memory = 'memory'): void
    {
        $index = $this->memory($memory);
        self::checkRange($offset, strlen($bytes));
        $this->request(pack('CVVV', 1, $offset, strlen($bytes), $index).$bytes, 1);
    }

    /** The index of a declared memory. */
    private function memory(string $name): int
    {
        $index = array_search($name, $this->memories, true);

        return is_int($index) ? $index : throw new \InvalidArgumentException("'$name' is not a declared memory");
    }

    /**
     * Sends a request and waits for its answer, of $length bytes. The driver
     * reads a whole request before it answers, so the pipes cannot deadlock.
     */
    private function request(string $request, int $length): string
    {
        [$stdin, $stdout] = $this->start();
        $answer = '';
        for ($sent = 0; $sent < strlen($request); $sent += $written) {
            $written = @fwrite($stdin, substr($request, $sent));
            if (false === $written || 0 === $written) {
                break;
            }
        }
        while (($missing = $length - strlen($answer)) > 0) {
            $chunk = fread($stdout, $missing);
            if (false === $chunk || '' === $chunk) {
                break;
            }
            $answer .= $chunk;
        }
        if (strlen($answer) < $length) {
            // the instance exited or trapped (or the runtime failed): the next
            // call starts afresh
            $stderr = trim((string) stream_get_contents($this->pipes[2]));
            $status = $this->stop();
            if (1 === preg_match('/wasm trap: (.*)/', $stderr, $match)) {
                throw new Trap($match[1]);
            }
            // proc_exit ends the process quietly; the runtimes' own failures
            // start with "Error: " (Wasmtime) or "unwasm: " (the Node.js driver)
            if ($status >= 0 && 1 !== preg_match('/^(Error|unwasm): /m', $stderr)) {
                throw new ProcExit($status);
            }
            throw new Trap(sprintf('the %s process ended: %s', $this->runtime(), $stderr));
        }

        return $answer;
    }

    /**
     * The pipes of the running process, started if needed.
     *
     * @return array<int, resource>
     */
    private function start(): array
    {
        if (null !== $this->process && proc_get_status($this->process)['running']) {
            return $this->pipes;
        }
        $this->stop();
        $process = proc_open($this->command(), [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException("cannot start {$this->runtime()}");
        }
        $this->process = $process;

        return $this->pipes = $pipes;
    }

    /**
     * Ends the process (the driver exits at the end of its input): its exit
     * status, -1 when unknown.
     */
    private function stop(): int
    {
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        $status = null !== $this->process ? proc_close($this->process) : -1;
        $this->process = null;
        $this->pipes = [];

        return $status;
    }

    /**
     * The command line of the process serving the requests.
     *
     * @return list<string>
     *
     * @throws \UnWasm\Compiler\CompileException when the module does not
     *                                           compile
     */
    abstract protected function command(): array;

    /** What runs the process, for messages: "Wasmtime", "Node.js". */
    abstract protected function runtime(): string;

    /** @throws Trap for a range outside 32-bit memory */
    private static function checkRange(int $offset, int $length): void
    {
        if ($offset < 0 || $length < 0 || $offset + $length > 4294967296) {
            throw Trap::memoryOutOfBounds();
        }
    }

    /** A value as an 8-byte slot (little-endian). */
    private static function encode(string $type, int|float $value): string
    {
        return match ($type) {
            'i32' => pack('V', (int) $value)."\0\0\0\0",
            'i64' => \PHP_INT_SIZE === 8 ? pack('P', (int) $value) : pack('V', (int) $value).($value < 0 ? "\xff\xff\xff\xff" : "\0\0\0\0"),
            'f32' => pack('g', (float) $value)."\0\0\0\0",
            default => pack('e', (float) $value),
        };
    }

    /**
     * A value from an 8-byte slot.
     *
     * @throws \OverflowException for an i64 that does not fit in a 32-bit PHP
     *                            int
     */
    private static function decode(string $type, string $slot): int|float
    {
        /** @var array<int, int|float> $value */
        $value = unpack(['i32' => 'V', 'i64' => \PHP_INT_SIZE === 8 ? 'P' : 'V2', 'f32' => 'g', 'f64' => 'e'][$type], $slot);
        if ('i32' === $type) {
            // unsigned on 64-bit PHP
            return \PHP_INT_SIZE === 8 && $value[1] >= 0x80000000 ? (int) $value[1] - 0x100000000 : $value[1];
        }
        if ('i64' === $type && \PHP_INT_SIZE === 4) {
            [, $low, $high] = $value;

            return $high === ($low < 0 ? -1 : 0) ? $low : throw new \OverflowException('an i64 result does not fit in a 32-bit PHP int');
        }

        return $value[1];
    }
}
