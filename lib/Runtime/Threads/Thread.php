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

/**
 * A thread of the {@see Scheduler}: a Fiber, or none for the main thread (the
 * code that called into WebAssembly first, which drives the others).
 *
 * @internal
 */
final class Thread
{
    /** Its call stack budget in use while others run (see CallStack::$used). */
    public int $used = 0;

    /**
     * The wait queue it is in (see {@see Scheduler::wait()}), null when it is
     * not waiting.
     */
    public ?string $waitsAt = null;

    /** When its wait times out (hrtime nanoseconds), null for never. */
    public int|float|null $deadline = null;

    /** Whether a notify ended its last wait (else it timed out). */
    public bool $woken = false;

    /** @param ?\Fiber<mixed, mixed, mixed, mixed> $fiber */
    public function __construct(public readonly ?\Fiber $fiber)
    {
    }

    /** Starts waiting in the queue $key until $deadline (null: none). */
    public function await(string $key, int|float|null $deadline): void
    {
        $this->waitsAt = $key;
        $this->deadline = $deadline;
        $this->woken = false;
    }

    /** Ends its wait: notified (woken), or timed out. */
    public function wake(bool $notified): void
    {
        $this->waitsAt = null;
        $this->deadline = null;
        $this->woken = $notified;
    }

    /** Whether it can run: started or not, not waiting and not finished. */
    public function runnable(): bool
    {
        return null === $this->waitsAt && null !== $this->fiber && !$this->fiber->isTerminated();
    }

    public function finished(): bool
    {
        return null !== $this->fiber && $this->fiber->isTerminated();
    }
}
