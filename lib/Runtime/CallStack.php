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

namespace UnWasm\Runtime;

use UnWasm\Runtime\Exception\Trap;

/**
 * The call stack budget of generated code, shared by all instances.
 *
 * Deep recursion in PHP does not throw: it ends in an uncatchable memory
 * exhaustion error. So a generated function that may recurse adds its frame
 * size (in 16-byte value slots) to $used on entry, subtracts it before
 * returning, and calls {@see self::exceeded()} when $used passes $limit. Host
 * entry points restore $used when a call ends, however it ends.
 *
 * The compiler decides both at compile time: which functions may recurse
 * (compiler/src/module/recursion.rs) and what a frame costs (frame_cost() in
 * compiler/src/func.rs). That cost is the frame without OPcache, whose
 * optimizer may shrink it a thousandfold (a large function's temporaries share
 * slots), so $used counts no less than the frames take either way, often far
 * more. The limit is therefore no measure of the stack itself, but of when to
 * look at the memory in use: the budget traps only when that is short.
 *
 * As a limit outlives the stack it was set at (the stack may unwind, then grow
 * again through other frames), it counts from no stack at all: the slots the
 * memory left could hold, were every slot to take the most it can. That is
 * 48 bytes: 16, which the VM stack's pages may take up to about 2.7 times over
 * (a frame just over 768 KiB gets a page of 1 MiB, alone in its 2 MiB chunk).
 * Deep recursion so looks again each time its stack takes part of what is left,
 * and traps once the limit no longer passes it.
 */
final class CallStack
{
    /** The most a slot takes (see the class). */
    private const SLOT_BYTES = 48;

    /**
     * The memory_limit assumed when it is unlimited (as `unwasm run` sets it):
     * recursion that never ends still traps.
     */
    private const UNLIMITED = 1 << 30;

    /**
     * Slots in use. Untyped, as both are: every checked call updates it, and
     * PHP checks the type of a typed static property on every update.
     *
     * @var int
     */
    public static $used = 0;

    /**
     * Slots at which generated code calls {@see self::exceeded()}: where the
     * budget next looks at the memory in use (0, the initial value: at the
     * next checked call).
     *
     * @var int
     */
    public static $limit = 0;

    /**
     * Called by generated code when $used passes $limit: traps when the
     * memory left no longer holds $used slots; otherwise moves the limit to
     * the slots it holds (see the class).
     */
    public static function exceeded(): void
    {
        $limit = intdiv(self::headroom(), self::SLOT_BYTES);
        if ($limit <= self::$used && gc_mem_caches() > 0) {
            $limit = intdiv(self::headroom(), self::SLOT_BYTES);
        }
        if ($limit <= self::$used) {
            throw Trap::callStackExhausted();
        }
        self::$limit = $limit;
    }

    /**
     * The bytes the call stack may still take: three quarters of memory_limit
     * (1 GiB when unlimited), the rest left for what runs after it, less the
     * memory PHP has taken (with the chunks it keeps for reuse).
     */
    public static function headroom(): int
    {
        $memoryLimit = Platform::memoryLimit();

        return intdiv($memoryLimit < 0 ? self::UNLIMITED : $memoryLimit, 4) * 3 - memory_get_usage(true);
    }
}
