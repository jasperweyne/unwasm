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

namespace UnWasm\Wasi\Calls;

use Psr\Clock\ClockInterface;
use Random\Randomizer;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Math\Target32\I64;
use UnWasm\Runtime\Threads\Scheduler;
use UnWasm\Wasi\Abi;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\ProcExit;
use UnWasm\Wasi\WasiError;

/**
 * WASI functions for the process environment: arguments, environment variables,
 * clocks, randomness and exiting.
 *
 * @internal
 */
final class EnvironmentCalls
{
    use Abi;

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     */
    public function __construct(
        private readonly Memory $memory,
        private readonly array $args,
        private readonly array $env,
        private readonly ClockInterface $clock,
        private readonly Randomizer $random,
    ) {
    }

    #[Syscall('args_get', 'ii:i')]
    public function argsGet(int $argv, int $buf): void
    {
        $this->storeStrings($this->args, $argv, $buf);
    }

    #[Syscall('args_sizes_get', 'ii:i')]
    public function argsSizesGet(int $countPtr, int $sizePtr): void
    {
        $this->storeSizes($this->args, $countPtr, $sizePtr);
    }

    #[Syscall('environ_get', 'ii:i')]
    public function environGet(int $environ, int $buf): void
    {
        $this->storeStrings($this->environment(), $environ, $buf);
    }

    #[Syscall('environ_sizes_get', 'ii:i')]
    public function environSizesGet(int $countPtr, int $sizePtr): void
    {
        $this->storeSizes($this->environment(), $countPtr, $sizePtr);
    }

    /** @return list<string> */
    private function environment(): array
    {
        $vars = [];
        foreach ($this->env as $name => $value) {
            $vars[] = "$name=$value";
        }

        return $vars;
    }

    /**
     * Stores the number of strings and their total size, NULs included.
     *
     * @param list<string> $strings
     */
    private function storeSizes(array $strings, int $countPtr, int $sizePtr): void
    {
        $this->memory->store($countPtr, pack('V', count($strings)));
        $this->memory->store($sizePtr, pack('V', array_sum(array_map(static fn (string $s): int => strlen($s) + 1, $strings))));
    }

    #[Syscall('clock_res_get', 'ii:i')]
    public function clockResGet(int $id, int $resPtr): void
    {
        $resolution = match ($id) {
            0 => 1000,          // realtime: microseconds
            1, 2, 3 => 1,       // monotonic and CPU time: hrtime()
            default => throw new WasiError(Errno::INVAL),
        };
        $this->memory->store($resPtr, self::packU64($resolution));
    }

    #[Syscall('clock_time_get', 'iIi:i')]
    public function clockTimeGet(int $id, int|I64 $precision, int $timePtr): void
    {
        if (0 === $id) {
            $now = $this->clock->now();
            $time = self::ns((int) $now->format('U'), 1000 * (int) $now->format('u'));
        } elseif ($id >= 1 && $id <= 3) {
            [$seconds, $nanos] = hrtime();
            $time = self::ns($seconds, $nanos);
        } else {
            throw new WasiError(Errno::INVAL);
        }
        $this->memory->store($timePtr, self::packU64($time));
    }

    #[Syscall('random_get', 'ii:i')]
    public function randomGet(int $buf, int $length): void
    {
        // the range is checked before the bytes are made: a huge length is
        // EFAULT, not an allocation (and on 32-bit PHP, not a negative one);
        // they are made a chunk at a time, so the host never holds them all
        $this->memory->checkBounds($buf, $length);
        for ($done = 0; ($chunk = min(65536, $length - $done)) > 0; $done += $chunk) {
            $this->memory->store($buf + $done, $this->random->getBytes($chunk));
        }
    }

    #[Syscall('proc_exit', 'i:')]
    public function procExit(int $code): never
    {
        throw new ProcExit($code);
    }

    #[Syscall('proc_raise', 'i:i')]
    public function procRaise(int $signal): void
    {
        throw new WasiError(Errno::NOSYS);
    }

    /** Lets the other threads run (wasi-threads, see {@see Scheduler::yield()}). */
    #[Syscall('sched_yield', ':i', faults: false)]
    public function schedYield(): void
    {
        Scheduler::yield();
    }

    /**
     * Writes strings with a NUL after each, and pointers to them.
     *
     * @param list<string> $strings
     */
    private function storeStrings(array $strings, int $listPtr, int $bufPtr): void
    {
        $offset = 0;
        foreach ($strings as $i => $string) {
            $this->memory->store($listPtr + 4 * $i, pack('V', $bufPtr + $offset));
            $this->memory->store($bufPtr + $offset, $string."\0");
            $offset += strlen($string) + 1;
        }
    }
}
