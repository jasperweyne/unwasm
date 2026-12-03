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

use UnWasm\Runtime\Math\Target32\I64;
use UnWasm\Wasi\Fd\Filetype;

/**
 * Host filesystem calls for WASI functions: errors as errnos, `filestat`
 * records, and timestamps.
 *
 * @internal
 */
final class HostFs
{
    use Abi;

    private const FSTFLAGS_ATIM = 1;
    private const FSTFLAGS_ATIM_NOW = 2;
    private const FSTFLAGS_MTIM = 4;
    private const FSTFLAGS_MTIM_NOW = 8;

    /**
     * Runs a filesystem function with warnings turned off; false becomes the
     * given errno.
     *
     * @template T
     *
     * @param \Closure(): (T|false) $fn
     *
     * @return T
     */
    public static function call(\Closure $fn, Errno $errno = Errno::IO): mixed
    {
        set_error_handler(static fn (): bool => true);
        try {
            $result = $fn();
        } finally {
            restore_error_handler();
        }

        return false === $result ? throw new WasiError($errno) : $result;
    }

    /**
     * Whether two stat() results are of the same file.
     *
     * @param array<int|string, int> $a
     * @param array<int|string, int> $b
     */
    public static function sameFile(array $a, array $b): bool
    {
        return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
    }

    /**
     * The 64-byte `filestat` of a stat() result.
     *
     * @param array<int|string, int> $stat
     */
    public static function filestat(array $stat, ?Filetype $filetype = null): string
    {
        $u64 = self::packU64(...);

        return $u64($stat['dev']).$u64($stat['ino'])
            .pack('Cx7', ($filetype ?? Filetype::ofMode($stat['mode']))->value)
            .$u64($stat['nlink']).$u64($stat['size'])
            .$u64(self::ns($stat['atime'], 0))
            .$u64(self::ns($stat['mtime'], 0))
            .$u64(self::ns($stat['ctime'], 0));
    }

    /**
     * Sets access and modification times (seconds precision), as `fstflags` ask.
     */
    public static function setTimes(string $path, int|I64 $atim, int|I64 $mtim, int $flags): void
    {
        if ((0 !== ($flags & self::FSTFLAGS_ATIM) && 0 !== ($flags & self::FSTFLAGS_ATIM_NOW))
            || (0 !== ($flags & self::FSTFLAGS_MTIM) && 0 !== ($flags & self::FSTFLAGS_MTIM_NOW))
            || 0 !== ($flags & ~0xF)) {
            throw new WasiError(Errno::INVAL);
        }
        clearstatcache(true, $path);
        $stat = self::call(static fn () => stat($path), Errno::NOENT);
        $seconds = static fn (int|I64 $ns): int => intdiv(self::int($ns), 1_000_000_000);
        $atime = match (true) {
            (bool) ($flags & self::FSTFLAGS_ATIM_NOW) => time(),
            (bool) ($flags & self::FSTFLAGS_ATIM) => $seconds($atim),
            default => $stat['atime'],
        };
        $mtime = match (true) {
            (bool) ($flags & self::FSTFLAGS_MTIM_NOW) => time(),
            (bool) ($flags & self::FSTFLAGS_MTIM) => $seconds($mtim),
            default => $stat['mtime'],
        };
        self::call(static fn () => touch($path, $mtime, $atime), Errno::ACCES);
    }
}
