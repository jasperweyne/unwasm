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

/**
 * What a guest may use of the host through WASI (see {@see Wasi}), so it cannot
 * exhaust the host process.
 */
final class Limits
{
    /**
     * @param int  $descriptors the open descriptors (standard streams and
     *                          preopens included)
     * @param ?int $fileSize    the size in bytes a guest may grow a file to
     *                          (EFBIG), null for no limit
     * @param int  $threads     the threads a guest may have running besides
     *                          the main one (wasi-threads, see
     *                          {@see WasiThreads}): each is an instance of
     *                          the module, and a Fiber
     */
    public function __construct(
        public readonly int $descriptors = 1024,
        public readonly ?int $fileSize = null,
        public readonly int $threads = 128,
    ) {
        if ($descriptors < 1 || (null !== $fileSize && $fileSize < 0) || $threads < 0) {
            throw new \InvalidArgumentException('limits must be positive');
        }
    }
}
