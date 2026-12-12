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

namespace UnWasm\Tests\Unit\Runtime\Threads;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\CallStack;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Threads\Scheduler;
use UnWasm\Runtime\Threads\Thread;
use UnWasm\Tests\Recorder;

/**
 * The scheduler on its own; generated code on it is tested in
 * tests/Threads.
 */
#[CoversClass(Scheduler::class)]
#[CoversClass(Thread::class)]
final class SchedulerTest extends TestCase
{
    private int $limit;

    protected function setUp(): void
    {
        $this->limit = CallStack::$limit;
    }

    protected function tearDown(): void
    {
        Scheduler::reset();
        CallStack::$used = 0;
        CallStack::$limit = $this->limit;
    }

    public function testNotifyWakesTheLongestWaitingFirst(): void
    {
        $memory = new Memory(1, 1, shared: true);
        $log = new Recorder();
        $a = Scheduler::spawn(static function () use ($memory, $log): void {
            $log->record('a'.Scheduler::wait($memory, 8, null));
        });
        Scheduler::spawn(static function () use ($memory, $log): void {
            $log->record('b'.Scheduler::wait($memory, 8, null));
        });
        Scheduler::yield();
        self::assertSame([], $log->values());

        // another address, another memory
        self::assertSame(0, Scheduler::notify($memory, 4, -1));
        self::assertSame(0, Scheduler::notify(new Memory(1, 1, shared: true), 8, -1));

        self::assertSame(1, Scheduler::notify($memory, 8, 1));
        Scheduler::join($a);
        self::assertSame(['a0'], $log->values());
        self::assertSame(1, Scheduler::notify($memory, 8, -1));
        Scheduler::run();
        self::assertSame(['a0', 'b0'], $log->values());
    }

    public function testTheMainThreadWaitsWhileOthersRun(): void
    {
        $memory = new Memory(1, 1, shared: true);
        $notified = new Recorder();
        Scheduler::spawn(static function () use ($memory, $notified): void {
            $notified->record(Scheduler::notify($memory, 0, 1));
        });

        self::assertSame(0, Scheduler::wait($memory, 0, null));
        self::assertSame([1], $notified->values());
    }

    public function testWaitsTimeOut(): void
    {
        $memory = new Memory(1, 1, shared: true);
        $result = new Recorder();
        Scheduler::spawn(static function () use ($memory, $result): void {
            $result->record(Scheduler::wait($memory, 0, 1e6));
        });
        Scheduler::run();
        self::assertSame([2], $result->values());

        // the main thread alone
        $start = hrtime(true);
        self::assertSame(2, Scheduler::wait($memory, 0, 1e6));
        self::assertGreaterThanOrEqual(1e6, hrtime(true) - $start);
        self::assertSame(0, Scheduler::notify($memory, 0, -1));
    }

    public function testWaitingWithoutTimeoutsDeadlocks(): void
    {
        $memory = new Memory(1, 1, shared: true);
        Scheduler::spawn(static fn () => Scheduler::wait($memory, 0, null));

        try {
            Scheduler::run();
            self::fail('no deadlock');
        } catch (Trap $e) {
            self::assertStringStartsWith('deadlock', $e->getMessage());
        }

        // the threads have ended
        self::assertSame(0, Scheduler::notify($memory, 0, -1));
        Scheduler::run();
    }

    public function testAThrowEndsEveryThread(): void
    {
        $memory = new Memory(1, 1, shared: true);
        $unwound = false;
        Scheduler::spawn(static function () use ($memory, &$unwound): void {
            try {
                Scheduler::wait($memory, 0, null);
            } finally {
                $unwound = true;
            }
        });
        Scheduler::spawn(static fn () => throw Trap::unreachable());

        try {
            Scheduler::run();
            self::fail('no trap');
        } catch (Trap $e) {
            self::assertSame('unreachable', $e->getMessage());
        }
        gc_collect_cycles();
        self::assertTrue($unwound);
        self::assertSame(0, Scheduler::notify($memory, 0, -1));
    }

    public function testOnlyTheMainThreadEndsTheThreads(): void
    {
        Scheduler::spawn(static fn () => Scheduler::reset());

        $this->expectException(\LogicException::class);
        Scheduler::run();
    }

    public function testThreadsHaveTheirOwnCallStackBudget(): void
    {
        CallStack::$limit = 1000;
        CallStack::$used = 7;
        $seen = new Recorder();
        $thread = Scheduler::spawn(static function () use ($seen): void {
            $seen->record(self::budget());
            CallStack::$used = 100;
            Scheduler::yield();
            $seen->record(self::budget());
        });

        // the limit less what the others use
        Scheduler::yield();
        self::assertSame([[0, 993]], $seen->values());
        self::assertSame([7, 900], self::budget());
        CallStack::$used = 20;
        Scheduler::join($thread);
        self::assertSame([[0, 993], [100, 980]], $seen->values());

        // without threads, the limit is the whole budget again
        self::assertSame([20, 1000], self::budget());
    }

    public function testSpinLetsTheOthersRun(): void
    {
        $set = new Recorder();
        $spins = new Recorder();
        $spinner = Scheduler::spawn(static function () use ($set, $spins): void {
            while ([] === $set->values()) {
                Scheduler::$spins = Scheduler::SPINS;
                Scheduler::spin();
                $spins->record(true);
            }
        });
        Scheduler::spawn(static fn () => $set->record(true));

        Scheduler::join($spinner);
        self::assertCount(1, $spins->values());
        self::assertSame(0, Scheduler::$spins);
    }

    /** @return array{int, int} CallStack::$used and $limit */
    private static function budget(): array
    {
        return [CallStack::$used, CallStack::$limit];
    }
}
