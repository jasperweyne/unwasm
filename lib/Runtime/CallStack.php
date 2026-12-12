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
 * compiler/src/func.rs).
 */
final class CallStack
{
    private const SLOT_BYTES = 16;

    /**
     * The share of memory_limit the budget may use, as a divisor. Functions on
     * no cycle of the call graph are not charged (they are on the stack at most
     * once), so their frames need the headroom left; that holds for realistic
     * modules, but is not computed.
     */
    private const MEMORY_SHARE = 4;

    /**
     * The memory_limit assumed when it is unlimited: PHP's default, as an
     * unlimited setting gives no measure of what the host can afford.
     */
    private const DEFAULT_MEMORY_LIMIT = 128 << 20;

    /**
     * Slots in use. Untyped, as both are: every checked call updates it, and
     * PHP checks the type of a typed static property on every update.
     *
     * @var int
     */
    public static $used = 0;

    /**
     * Slots at which "call stack exhausted" is trapped. Hosts may set it; 0
     * (the initial value) takes the default on first use: a quarter of
     * memory_limit (see {@see self::defaultLimit()}).
     *
     * @var int
     */
    public static $limit = 0;

    /**
     * Called by generated code when $used passes $limit: takes the default
     * limit if none is set yet, and traps when it is still passed.
     */
    public static function exceeded(): void
    {
        if (0 === self::$limit) {
            self::$limit = self::limit();
            if (self::$used <= self::$limit) {
                return;
            }
        }
        throw Trap::callStackExhausted();
    }

    /** The limit in effect: $limit, or the default while it is 0. */
    public static function limit(): int
    {
        return 0 !== self::$limit ? self::$limit : self::defaultLimit(Platform::memoryLimit());
    }

    /**
     * The default limit: a quarter of memory_limit, in slots.
     *
     * @param int $memoryLimit memory_limit in bytes, -1 when unlimited (see
     *                         {@see Platform::memoryLimit()})
     */
    public static function defaultLimit(int $memoryLimit): int
    {
        $memory = $memoryLimit < 0 ? self::DEFAULT_MEMORY_LIMIT : $memoryLimit;

        return intdiv(intdiv($memory, self::MEMORY_SHARE), self::SLOT_BYTES);
    }
}
