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

namespace UnWasm\Runtime\Threads;

use UnWasm\Runtime\CallStack;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;

/**
 * The threads of WebAssembly modules (the threads proposal), as Fibers that
 * take turns: one runs at a time, until it waits (memory.atomic.wait), yields
 * or finishes. So atomic accesses are plain ones, and threads make progress,
 * but not in parallel.
 *
 * The main thread, the code that called into WebAssembly first, is no Fiber:
 * it drives the others whenever it waits, yields or joins one, and only then.
 * Spawned threads run nowhere else, so a main thread that never waits leaves
 * them unstarted. A trap (any exception) in a thread ends every thread: it is
 * thrown where the main thread drives them.
 *
 * Generated code counts atomic operations in $spins and calls spin() every
 * SPINS of them, so a thread that spins on a flag without waiting (atomic
 * loads in a loop) lets the others run, which may set it.
 *
 * Each thread has its own call stack budget in use (CallStack::$used, which
 * host entry points restore), swapped when threads switch. The limit stays
 * shared: while threads exist, a thread's limit is the limit less what the
 * others use, as all their frames take memory at once.
 *
 * The state is static: one set of threads per process (or request), like the
 * threads of a native process.
 */
final class Scheduler
{
    /** Atomic operations between two calls of {@see self::spin()}. */
    public const SPINS = 1024;

    /** Atomic operations since the last {@see self::spin()}. */
    public static int $spins = 0;

    /** @var list<Thread> the spawned threads that have not finished */
    private static array $threads = [];

    private static ?Thread $main = null;

    /** The spawned thread that runs, null when the main thread does. */
    private static ?Thread $current = null;

    /** @var array<string, list<Thread>> the waiting threads by address, in order of arrival */
    private static array $queues = [];

    /** The call stack limit to share while threads exist. */
    private static ?int $limit = null;

    /**
     * A new thread, which runs $entry when the main thread first drives the
     * threads.
     */
    public static function spawn(\Closure $entry): Thread
    {
        $thread = new Thread(new \Fiber($entry));
        self::$threads[] = $thread;
        self::$limit ??= CallStack::limit();

        return $thread;
    }

    /**
     * Waits at an address of a memory until notified (0) or until $timeout
     * nanoseconds have passed (2; null: no timeout). The main thread drives
     * the others meanwhile.
     *
     * @throws Trap when every thread waits without a timeout
     */
    public static function wait(Memory $memory, int $address, int|float|null $timeout): int
    {
        $thread = self::$current ?? (self::$main ??= new Thread(null));
        $key = spl_object_id($memory).':'.$address;
        $thread->await($key, null === $timeout ? null : hrtime(true) + $timeout);
        self::$queues[$key][] = $thread;
        if (null !== self::$current) {
            \Fiber::suspend();
        } else {
            self::drive(static fn (): bool => null === $thread->waitsAt);
        }

        return $thread->woken ? 0 : 2;
    }

    /**
     * memory.atomic.notify: wakes up to $count threads waiting at an address
     * of a memory, the longest waiting first (a negative $count, an unsigned
     * one of 2^31 or more, wakes all); returns how many it woke (none on a
     * memory that is not shared, which no thread waits on). They run when
     * they get their turn.
     */
    public static function notify(Memory $memory, int $address, int $count): int
    {
        $key = spl_object_id($memory).':'.$address;
        $woken = 0;
        while (($count < 0 || $woken < $count) && isset(self::$queues[$key][0])) {
            array_shift(self::$queues[$key])->wake(true);
            ++$woken;
        }
        if ([] === (self::$queues[$key] ?? null)) {
            unset(self::$queues[$key]);
        }

        return $woken;
    }

    /**
     * Lets the other threads run: a spawned thread until its next turn, the
     * main thread for one turn of each of them.
     */
    public static function yield(): void
    {
        if (null !== self::$current) {
            \Fiber::suspend();
        } else {
            self::round();
        }
    }

    /** Called by generated code every SPINS atomic operations. */
    public static function spin(): void
    {
        self::$spins = 0;
        self::yield();
    }

    /** Returns once $thread has finished, running the threads meanwhile. */
    public static function join(Thread $thread): void
    {
        if (null !== self::$current) {
            while (!$thread->finished()) {
                \Fiber::suspend();
            }

            return;
        }
        self::drive(static fn (): bool => $thread->finished());
    }

    /** Runs the threads until all have finished. */
    public static function run(): void
    {
        if (null !== self::$current) {
            throw new \LogicException('only the main thread runs all threads');
        }
        self::drive(static fn (): bool => [] === self::$threads);
    }

    /**
     * Ends every spawned thread and forgets every wait: when a program ends
     * with threads left (its main thread returned, or exited).
     */
    public static function reset(): void
    {
        if (null !== self::$current) {
            throw new \LogicException('only the main thread ends the threads');
        }
        // their Fibers unwind as they are destroyed, running finally blocks
        // that may set CallStack::$used: the main thread's is kept
        $used = CallStack::$used;
        self::$threads = [];
        self::$queues = [];
        self::$current = null;
        self::$main = null;
        self::$spins = 0;
        if (null !== self::$limit) {
            CallStack::$limit = self::$limit;
            self::$limit = null;
        }
        CallStack::$used = $used;
    }

    /**
     * Runs the threads, a round at a time, until $done; sleeps while none can
     * run.
     *
     * @param \Closure(): bool $done
     */
    private static function drive(\Closure $done): void
    {
        while (!$done()) {
            if (!self::round()) {
                self::sleep();
            }
        }
    }

    /**
     * Ends the waits that timed out and gives each thread that can run a
     * turn; whether either happened. Ends every thread when one throws,
     * rethrowing it.
     */
    private static function round(): bool
    {
        $progress = self::expire();
        try {
            foreach (self::$threads as $thread) {
                if ($thread->runnable()) {
                    self::resume($thread);
                    $progress = true;
                }
            }
        } catch (\Throwable $e) {
            self::reset();

            throw $e;
        }

        return $progress;
    }

    /** Gives $thread its turn, on its own call stack budget. */
    private static function resume(Thread $thread): void
    {
        $main = self::$main ??= new Thread(null);
        $fiber = $thread->fiber;
        assert(null !== $fiber);
        $main->used = CallStack::$used;
        CallStack::$used = $thread->used;
        CallStack::$limit = self::limit($thread);
        self::$current = $thread;
        try {
            $fiber->isStarted() ? $fiber->resume() : $fiber->start();
        } finally {
            self::$current = null;
            $thread->used = CallStack::$used;
            CallStack::$used = $main->used;
        }
        if ($fiber->isTerminated()) {
            self::$threads = array_values(array_filter(self::$threads, static fn (Thread $t): bool => $t !== $thread));
        }
        if ([] === self::$threads && null !== self::$limit) {
            CallStack::$limit = self::$limit;
            self::$limit = null;
        } else {
            CallStack::$limit = self::limit($main);
        }
    }

    /** The call stack limit of $thread: the shared one less the others' use. */
    private static function limit(Thread $thread): int
    {
        $others = 0;
        foreach ([self::$main, ...self::$threads] as $t) {
            if (null !== $t && $t !== $thread) {
                $others += $t->used;
            }
        }

        // not 0, which takes the default (see CallStack::exceeded())
        return max(1, (self::$limit ?? 0) - $others);
    }

    /** Ends the waits whose timeout has passed; whether there were any. */
    private static function expire(): bool
    {
        $expired = false;
        $now = hrtime(true);
        foreach (self::$queues as $key => $queue) {
            $waiting = [];
            foreach ($queue as $thread) {
                if (null !== $thread->deadline && $thread->deadline <= $now) {
                    $thread->wake(false);
                    $expired = true;
                } else {
                    $waiting[] = $thread;
                }
            }
            if ([] === $waiting) {
                unset(self::$queues[$key]);
            } else {
                self::$queues[$key] = $waiting;
            }
        }

        return $expired;
    }

    /**
     * Sleeps until the earliest timeout, when no thread can run.
     *
     * @throws Trap when no wait has a timeout: nothing can end them, so every
     *              thread ends
     */
    private static function sleep(): void
    {
        $deadline = null;
        foreach (self::$queues as $queue) {
            foreach ($queue as $thread) {
                if (null !== $thread->deadline && (null === $deadline || $thread->deadline < $deadline)) {
                    $deadline = $thread->deadline;
                }
            }
        }
        if (null === $deadline) {
            self::reset();

            throw Trap::deadlock();
        }
        $ns = $deadline - hrtime(true);
        if ($ns > 0) {
            $seconds = (int) floor($ns / 1e9);
            time_nanosleep($seconds, (int) ($ns - $seconds * 1e9));
        }
    }
}
