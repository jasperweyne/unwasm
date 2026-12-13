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

use UnWasm\Runtime\Exception\UnsupportedPlatformException;

/**
 * Capabilities of the PHP host, probed at runtime instead of assumed.
 */
final class Platform
{
    private static ?self $host = null;

    /**
     * @param int  $intSize PHP_INT_SIZE in bytes (4 or 8)
     * @param bool $ieee754 Floats are IEEE-754 binary64
     * @param bool $opcache OPcache is enabled for the current SAPI
     */
    public function __construct(
        public readonly int $intSize,
        public readonly bool $ieee754,
        public readonly bool $opcache,
    ) {
    }

    /** The probed capabilities of the current host, cached per process. */
    public static function host(): self
    {
        return self::$host ??= self::detect();
    }

    private static function detect(): self
    {
        return new self(
            intSize: PHP_INT_SIZE,
            ieee754: "\x00\x00\x00\x00\x00\x00\xf0\x3f" === pack('e', 1.0),
            opcache: self::probeOpcache(),
        );
    }

    /** Whether this host can run code generated for the given target. */
    public function supports(Target $target): bool
    {
        return $this->ieee754 && $this->intSize >= $target->requiredIntSize();
    }

    /** The fastest target this host can run (what JIT compilation uses). */
    public function bestTarget(): Target
    {
        foreach ([Target::Int64, Target::Int32] as $target) {
            if ($this->supports($target)) {
                return $target;
            }
        }

        throw new UnsupportedPlatformException($this->describeUnsupported());
    }

    /**
     * @throws UnsupportedPlatformException when code for this target cannot run here
     */
    public function assertSupports(Target $target): void
    {
        if ($this->supports($target)) {
            return;
        }

        throw new UnsupportedPlatformException(!$this->ieee754 ? $this->describeUnsupported() : sprintf('Code compiled for target "%s" needs %d-bit PHP integers, but this PHP build has %d-bit integers. Recompile the module for target "%s".', $target->value, $target->requiredIntSize() * 8, $this->intSize * 8, Target::Int32->value));
    }

    private function describeUnsupported(): string
    {
        return $this->ieee754
            ? sprintf('Unsupported PHP integer size of %d bytes.', $this->intSize)
            : 'This PHP build does not use IEEE-754 binary64 floats, which WebAssembly requires.';
    }

    private static function probeOpcache(): bool
    {
        if (!function_exists('opcache_get_status')) {
            return false;
        }

        $status = @opcache_get_status(false);
        // with only the file cache (as bin/unwasm restarts), the status says
        // disabled, as it reports the shared memory
        $fileCacheOnly = filter_var(ini_get('opcache.file_cache_only'), \FILTER_VALIDATE_BOOL)
            && filter_var(ini_get(\PHP_SAPI === 'cli' ? 'opcache.enable_cli' : 'opcache.enable'), \FILTER_VALIDATE_BOOL);

        return is_array($status) && (($status['opcache_enabled'] ?? false) === true || $fileCacheOnly);
    }

    /**
     * The current memory_limit in bytes, -1 when unlimited (read live, not
     * cached).
     */
    public static function memoryLimit(): int
    {
        $limit = trim(ini_get('memory_limit'));
        if ('' === $limit || '-1' === $limit) {
            return -1;
        }

        // ini_parse_quantity() is available since PHP 8.2 and understands K/M/G
        // suffixes.
        return @ini_parse_quantity($limit);
    }
}
