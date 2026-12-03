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

namespace UnWasm\Engine;

/** What PHP reads from a module before an engine takes it. */
final class Module
{
    /**
     * Whether a module exports a function named `_start` (a command): read from
     * the export section of the binary format, matched in the text format.
     */
    public static function isCommand(string $wasm): bool
    {
        if (!str_starts_with($wasm, "\0asm")) {
            // without comments, which could mention it
            $text = preg_replace('/;;[^\n]*|\(;.*?;\)/s', '', $wasm) ?? $wasm;

            return 1 === preg_match('/\(\s*export\s+"_start"/', $text);
        }
        $at = 8;
        while ($at < strlen($wasm)) {
            $id = ord($wasm[$at++]);
            $size = self::leb128($wasm, $at);
            if (7 !== $id) {
                $at += $size;
                continue;
            }
            for ($count = self::leb128($wasm, $at); $count > 0; --$count) {
                $length = self::leb128($wasm, $at);
                $name = substr($wasm, $at, $length);
                $at += $length;
                $kind = ord($wasm[$at++] ?? "\0");
                self::leb128($wasm, $at);
                if ('_start' === $name && 0 === $kind) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    /**
     * An unsigned LEB128 u32 at $at, which moves past it. A value that does not
     * fit a PHP int (2^31 and up on 32-bit PHP) only reads as one past the end:
     * such a module is malformed or too large, and fails later.
     */
    private static function leb128(string $wasm, int &$at): int
    {
        $value = 0;
        for ($shift = 0; $shift < 35 && $at < strlen($wasm); $shift += 7) {
            $byte = ord($wasm[$at++]);
            $value |= ($byte & 0x7F) << $shift;
            if ($byte < 0x80) {
                break;
            }
        }

        return $value >= 0 ? $value : \PHP_INT_MAX;
    }
}
