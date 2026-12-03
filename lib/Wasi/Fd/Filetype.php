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

/** WASI preview1 file types (`filetype`). */
enum Filetype: int
{
    case UNKNOWN = 0;
    case BLOCK_DEVICE = 1;
    case CHARACTER_DEVICE = 2;
    case DIRECTORY = 3;
    case REGULAR_FILE = 4;
    case SOCKET_DGRAM = 5;
    case SOCKET_STREAM = 6;
    case SYMBOLIC_LINK = 7;

    /** The type of a host file, from the mode stat() gives. */
    public static function ofMode(int $mode): self
    {
        return match ($mode & 0o170000) {
            0o040000 => self::DIRECTORY,
            0o100000 => self::REGULAR_FILE,
            0o120000 => self::SYMBOLIC_LINK,
            0o020000 => self::CHARACTER_DEVICE,
            0o060000 => self::BLOCK_DEVICE,
            0o140000 => self::SOCKET_STREAM,
            default => self::UNKNOWN,
        };
    }
}
