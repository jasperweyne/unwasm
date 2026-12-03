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

namespace UnWasm\Wasi\Fd;

/** A file, socket or standard stream, backed by a PHP stream resource. */
final class StreamDescriptor extends Descriptor
{
    /**
     * @param resource $stream
     * @param ?string  $root     for a file opened by `path_open`: its preopen's
     *                           host directory
     * @param string   $relative and its path below that, as walked (see
     *                           {@see DirectoryDescriptor})
     * @param bool     $owned    whether the guest opened it, so closing it
     *                           closes the stream (not a standard stream or a
     *                           socket the host gave)
     */
    public function __construct(
        public readonly mixed $stream,
        public readonly ?string $root,
        public readonly string $relative,
        Filetype $filetype,
        int $rightsBase,
        int $rightsInheriting,
        int $flags = 0,
        public readonly bool $owned = false,
    ) {
        parent::__construct($filetype, $rightsBase, $rightsInheriting, $flags);
    }
}
