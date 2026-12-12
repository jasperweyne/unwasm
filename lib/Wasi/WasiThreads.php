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

namespace UnWasm\Wasi;

use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\HostModule;
use UnWasm\Runtime\Instance;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\Threads\Scheduler;
use UnWasm\Runtime\Threads\Thread;

/**
 * wasi-threads: the `wasi` `thread-spawn` function, a host module. A thread is
 * a new instance of the module, linked as the first one was (so to the same
 * shared memory), that runs its `wasi_thread_start(tid, start_arg)` export in
 * a thread of the {@see Scheduler}: threads take turns, they do not run in
 * parallel.
 *
 * provide() sets it up for a module that imports it, with the shared memory
 * the module imports, as a host creates it:
 *
 *     $linker = new Linker();
 *     $linker->register(Wasi::MODULE, $wasi);
 *     WasiThreads::provide($linker, $class);
 *     $exitCode = $wasi->start($linker->instantiate($class));
 *
 * As in a process, a trap or `proc_exit` in any thread ends every thread, and
 * so does the end of `_start` ({@see Wasi::start()}).
 */
final class WasiThreads implements HostModule
{
    /** The module name wasi-threads modules import from. */
    public const MODULE = 'wasi';

    /** The export each instance starts its thread with. */
    public const START = 'wasi_thread_start';

    private readonly FuncRef $spawn;

    /** @var ?class-string<CompiledModule> the module whose instances are the threads */
    private ?string $class = null;

    /** @var list<Thread> the threads spawned, until found finished */
    private array $threads = [];

    private int $tid = 0;

    private readonly Limits $limits;

    /**
     * @param Linker  $linker instantiates the threads: the Linker of the
     *                        module, this registered in it
     * @param ?Limits $limits the threads that may run (see
     *                        {@see Limits::$threads}), default: Limits'
     *                        defaults
     */
    public function __construct(
        private readonly Linker $linker,
        ?Limits $limits = null,
    ) {
        $this->limits = $limits ?? new Limits();
        $this->spawn = FuncRef::host('i:i', $this->spawn(...));
    }

    /**
     * Sets wasi-threads up for a module when it imports `thread-spawn`:
     * registers a WasiThreads in the Linker and defines each shared memory the
     * module imports, new, of the size it imports. Returns whether it did.
     *
     * @param class-string<CompiledModule> $class
     */
    public static function provide(Linker $linker, string $class, ?Limits $limits = null): bool
    {
        if (!self::spawns($class)) {
            return false;
        }
        foreach ($class::IMPORTS as [$module, $name, $kind, $type]) {
            if ('memory' === $kind && is_array($type) && true === $type[3]) {
                [$minimum, $maximum, $is64] = $type;
                assert(is_int($minimum) && (null === $maximum || is_int($maximum)) && is_bool($is64));
                $linker->define($module, $name, new Memory($minimum, $maximum, $is64, true));
            }
        }
        $linker->register(self::MODULE, new self($linker, $limits));

        return true;
    }

    /**
     * Whether a module imports `thread-spawn`.
     *
     * @param class-string<CompiledModule> $class
     */
    private static function spawns(string $class): bool
    {
        foreach ($class::IMPORTS as [$module, $name]) {
            if (self::MODULE === $module && 'thread-spawn' === $name) {
                return true;
            }
        }

        return false;
    }

    public function export(string $name): ?FuncRef
    {
        return 'thread-spawn' === $name ? $this->spawn : null;
    }

    /**
     * Takes the importer's module as the one the threads are instances of: a
     * process runs one module.
     */
    public function linked(Instance $importer): void
    {
        // the Linker links compiled modules
        assert($importer instanceof CompiledModule);
        if (null !== $this->class && !$importer instanceof $this->class) {
            throw new LinkException('this WasiThreads serves another module already: use one per module');
        }
        if (!$importer->export(self::START) instanceof FuncRef) {
            throw new LinkException('a module importing wasi.thread-spawn must export '.self::START);
        }
        $this->class = $importer::class;
    }

    /**
     * `thread-spawn`: a new thread, running `wasi_thread_start($tid, $arg)`
     * once it gets its turn; its id, or a negative errno.
     */
    private function spawn(int $arg): int
    {
        $this->threads = array_values(array_filter($this->threads, static fn (Thread $t): bool => !$t->finished()));
        if (count($this->threads) >= $this->limits->threads) {
            return -Errno::AGAIN->value;
        }
        $class = $this->class ?? throw new \LogicException('wasi-threads is not linked to a module');
        $instance = $this->linker->instantiate($class);
        $tid = ++$this->tid;
        $this->threads[] = Scheduler::spawn(static fn () => $instance->invoke(self::START, $tid, $arg));

        return $tid;
    }
}
