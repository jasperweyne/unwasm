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

use UnWasm\Runtime\Extern\Memory;
use UnWasm\Wasi\Abi;
use UnWasm\Wasi\Errno;
use UnWasm\Wasi\Fd\Descriptors;
use UnWasm\Wasi\Fd\Filetype;
use UnWasm\Wasi\Fd\StreamDescriptor;
use UnWasm\Wasi\WasiError;

/**
 * `poll_oneoff`: sockets wait until they can be read (or accepted from) or
 * written, as stream_select() tells; other descriptors are always ready.
 *
 * @internal
 */
final class PollCalls
{
    use Abi;

    public function __construct(
        private readonly Memory $memory,
        private readonly Descriptors $fds,
    ) {
    }

    #[Syscall('poll_oneoff', 'iiii:i')]
    public function pollOneoff(int $in, int $out, int $count, int $neventsPtr): void
    {
        if (0 === $count) {
            throw new WasiError(Errno::INVAL);
        }
        $subs = self::guestBytes($this->memory, $in, 48 * $count);
        // an event: userdata, error, type, then nbytes and flags (left 0)
        $event = static fn (string $userdata, Errno $error, int $tag): string => $userdata.pack('vCx5', $error->value, $tag).str_repeat("\0", 16);
        $ready = [];
        $timers = [];
        /** @var list<array{string, int, resource}> $sockets userdata, tag and stream of socket subscriptions */
        $sockets = [];
        for ($i = 0; $i < $count; ++$i) {
            $userdata = substr($subs, 48 * $i, 8);
            $tag = ord($subs[48 * $i + 8]);
            if (0 === $tag) {
                // clock: id (u32, then padding), timeout (u64 ns, at 8),
                // precision (at 16), flags (at 24; 1 = absolute); timed in
                // float nanoseconds, which also works on 32-bit PHP
                $clock = self::unpack('Vid/x4/Vlo/Vhi/x8/vflags', $subs, 48 * $i + 16);
                $timeout = self::unsigned($clock['hi']) * 4294967296.0 + self::unsigned($clock['lo']);
                if (0 !== ($clock['flags'] & 1)) {
                    [$s, $ns] = hrtime();
                    $timeout -= 0 === $clock['id'] ? microtime(true) * 1e9 : $s * 1e9 + $ns;
                }
                $timers[] = [$userdata, max(0.0, $timeout)];
            } elseif (1 === $tag || 2 === $tag) {
                $fd = self::unpack('V', $subs, 48 * $i + 16)[1];
                $desc = $this->fds->has($fd) ? $this->fds->get($fd) : null;
                if ($desc instanceof StreamDescriptor && Filetype::SOCKET_STREAM === $desc->filetype) {
                    $sockets[] = [$userdata, $tag, $desc->stream];
                } else {
                    // files and standard streams are always ready
                    $ready[] = $event($userdata, null === $desc ? Errno::BADF : Errno::SUCCESS, $tag);
                }
            } else {
                throw new WasiError(Errno::INVAL);
            }
        }
        // wait for a socket or the first clock (without clocks, for a socket;
        // not at all when something is ready)
        $wait = [] !== $ready ? 0.0 : ([] !== $timers ? min(array_column($timers, 1)) : null);
        $seconds = null === $wait ? null : floor($wait / 1e9);
        $nanos = null === $wait ? 0.0 : fmod($wait, 1e9);
        $start = hrtime(true);
        if ([] !== $sockets) {
            $read = array_column(array_filter($sockets, static fn (array $s): bool => 1 === $s[1]), 2);
            $write = array_column(array_filter($sockets, static fn (array $s): bool => 2 === $s[1]), 2);
            $except = null;
            if (false !== @stream_select($read, $write, $except, null === $seconds ? null : (int) min($seconds, \PHP_INT_MAX), (int) ($nanos / 1e3))) {
                foreach ($sockets as [$userdata, $tag, $stream]) {
                    if (in_array($stream, 1 === $tag ? $read : $write, true)) {
                        $ready[] = $event($userdata, Errno::SUCCESS, $tag);
                    }
                }
            }
        } elseif ($wait > 0) {
            time_nanosleep((int) min($seconds, \PHP_INT_MAX), (int) $nanos);
        }
        // the clocks that ran out: when nothing else is ready, all at the wait
        $elapsed = [] === $ready ? (float) $wait : hrtime(true) - $start;
        foreach ($timers as [$userdata, $timeout]) {
            if ($timeout <= $elapsed) {
                $ready[] = $event($userdata, Errno::SUCCESS, 0);
            }
        }
        $this->memory->store($out, implode('', $ready));
        $this->memory->store($neventsPtr, pack('V', count($ready)));
    }

    /** A 32-bit value read as unsigned, as a float. */
    private static function unsigned(int $value): float
    {
        return $value < 0 ? $value + 4294967296.0 : (float) $value;
    }
}
