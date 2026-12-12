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

use UnWasm\Compiler\CompileException;

/** What PHP reads from a module before an engine takes it. */
final class Module
{
    private const NUMBERS = ["\x7f" => 'i32', "\x7e" => 'i64', "\x7d" => 'f32', "\x7c" => 'f64'];

    /**
     * Whether a module exports a function named `_start` (a command): read from
     * the export section of the binary format, matched in the text format.
     */
    public static function isCommand(string $wasm): bool
    {
        if (!str_starts_with($wasm, "\0asm")) {
            return 1 === preg_match('/\(\s*export\s+"_start"/', self::uncommented($wasm));
        }

        return "\x00" === (self::exports($wasm)['_start'][0] ?? null);
    }

    /**
     * Whether a module imports the function `wasi` `thread-spawn` (it runs
     * threads, wasi-threads): read from the import section of the binary
     * format, matched in the text format.
     */
    public static function spawnsThreads(string $wasm): bool
    {
        if (!str_starts_with($wasm, "\0asm")) {
            return 1 === preg_match('/\(\s*import\s+"wasi"\s+"thread-spawn"/', self::uncommented($wasm));
        }
        [$at, $end] = self::section($wasm, 2) ?? [0, 0];
        // the names and kind as encoded: nothing else in the section (names,
        // indices, limits) reads as them
        $found = strpos(substr($wasm, $at, $end - $at), "\x04wasi\x0cthread-spawn\x00");

        return false !== $found;
    }

    /**
     * Refuses a module that spawns threads, for a runtime that runs none.
     *
     * @throws CompileException
     */
    public static function refuseThreads(string $wasm, string $runtime): void
    {
        if (self::spawnsThreads($wasm)) {
            throw new CompileException("$runtime runs no wasi-threads modules (importing wasi.thread-spawn)");
        }
    }

    /**
     * The exported functions whose parameters and results are all numbers, as
     * Engine::instantiate() takes them: name => [parameter types, result types],
     * of i32, i64, f32 and f64. Read from the binary format: the type, import,
     * function and export sections.
     *
     * @return array<string, array{list<string>, list<string>}>
     *
     * @throws \InvalidArgumentException for the text format
     */
    public static function functions(string $wasm): array
    {
        if (!str_starts_with($wasm, "\0asm")) {
            throw new \InvalidArgumentException('the functions of a module in the text format cannot be read: declare them (name => [parameter types, result types])');
        }
        $length = strlen($wasm);
        /** @var list<?array{list<string>, list<string>}> $types per type index, a function type of numbers, else null */
        $types = [];
        for ($count = self::entries($wasm, 1, $at); $count > 0 && $at < $length; --$count) {
            $group = 1;
            if ("\x4e" === $wasm[$at]) {
                ++$at;
                $group = self::leb128($wasm, $at);
            }
            for (; $group > 0 && $at < $length; --$group) {
                $types[] = self::subType($wasm, $at);
            }
        }

        // per function index (the imported ones first), its type index
        $funcs = [];
        for ($count = self::entries($wasm, 2, $at); $count > 0 && $at < $length; --$count) {
            $at += self::leb128($wasm, $at);
            $at += self::leb128($wasm, $at);
            $kind = self::byte($wasm, $at);
            if ("\x00" === $kind) {
                $funcs[] = self::leb128($wasm, $at);
            } elseif ("\x03" === $kind) {
                // a global: its type and mutability
                self::valType($wasm, $at);
                ++$at;
            } elseif ("\x04" === $kind) {
                // a tag: its attribute and type
                ++$at;
                self::leb128($wasm, $at);
            } else {
                // a table (its element type and limits) or a memory (limits):
                // a flag, a minimum and, with bit 0 set, a maximum
                if ("\x01" === $kind) {
                    self::valType($wasm, $at);
                }
                $flags = ord(self::byte($wasm, $at));
                self::leb128($wasm, $at);
                if (0 !== ($flags & 1)) {
                    self::leb128($wasm, $at);
                }
            }
        }
        for ($count = self::entries($wasm, 3, $at); $count > 0 && $at < $length; --$count) {
            $funcs[] = self::leb128($wasm, $at);
        }

        $functions = [];
        foreach (self::exports($wasm) as $name => [$kind, $index]) {
            $type = "\x00" === $kind ? $types[$funcs[$index] ?? -1] ?? null : null;
            if (null !== $type) {
                $functions[$name] = $type;
            }
        }

        return $functions;
    }

    /**
     * The exports of the binary format: name => [kind, index].
     *
     * @return array<string, array{string, int}>
     */
    private static function exports(string $wasm): array
    {
        $exports = [];
        for ($count = self::entries($wasm, 7, $at); $count > 0 && $at < strlen($wasm); --$count) {
            $length = self::leb128($wasm, $at);
            $name = substr($wasm, $at, $length);
            $at += $length;
            $exports[$name] = [self::byte($wasm, $at), self::leb128($wasm, $at)];
        }

        return $exports;
    }

    /**
     * The number of entries of section $id of the binary format (0 without
     * it), with $at moved to the first.
     *
     * @param-out int $at
     */
    private static function entries(string $wasm, int $id, ?int &$at): int
    {
        [$at, $end] = self::section($wasm, $id) ?? [0, 0];

        return $at < $end ? self::leb128($wasm, $at) : 0;
    }

    /**
     * A type of the type section: a function type of numbers, else null (other
     * function types, structs, arrays).
     *
     * @return ?array{list<string>, list<string>}
     */
    private static function subType(string $wasm, int &$at): ?array
    {
        $form = self::byte($wasm, $at);
        // `sub` and `sub final`: the supertypes, then the type
        if ("\x50" === $form || "\x4f" === $form) {
            for ($count = self::leb128($wasm, $at); $count > 0 && $at < strlen($wasm); --$count) {
                self::leb128($wasm, $at);
            }
            $form = self::byte($wasm, $at);
        }
        if ("\x60" === $form) {
            $params = self::valTypes($wasm, $at);
            $results = self::valTypes($wasm, $at);

            return in_array(null, $params, true) || in_array(null, $results, true) ? null : [$params, $results];
        }
        // a struct's fields, or an array's field: a type and its mutability
        for ($count = "\x5f" === $form ? self::leb128($wasm, $at) : 1; $count > 0 && $at < strlen($wasm); --$count) {
            self::valType($wasm, $at);
            ++$at;
        }

        return null;
    }

    /**
     * A vector of value types, as valType() reads each.
     *
     * @return list<?string>
     */
    private static function valTypes(string $wasm, int &$at): array
    {
        $types = [];
        for ($count = self::leb128($wasm, $at); $count > 0 && $at < strlen($wasm); --$count) {
            $types[] = self::valType($wasm, $at);
        }

        return $types;
    }

    /**
     * A value type (or a packed storage type): its name for a number, else
     * null.
     */
    private static function valType(string $wasm, int &$at): ?string
    {
        $type = self::byte($wasm, $at);
        // `ref` and `ref null`: a heap type, an s33
        if ("\x63" === $type || "\x64" === $type) {
            self::leb128($wasm, $at);
        }

        return self::NUMBERS[$type] ?? null;
    }

    /** The byte at $at, which moves past it ("\0" past the end). */
    private static function byte(string $wasm, int &$at): string
    {
        return $wasm[$at++] ?? "\0";
    }

    /** The text format without comments, which could mention anything. */
    private static function uncommented(string $wat): string
    {
        return preg_replace('/;;[^\n]*|\(;.*?;\)/s', '', $wat) ?? $wat;
    }

    /**
     * Where the contents of section $id of the binary format start and end,
     * null without it.
     *
     * @return ?array{int, int}
     */
    private static function section(string $wasm, int $id): ?array
    {
        $at = 8;
        while ($at < strlen($wasm)) {
            $section = ord($wasm[$at++]);
            $size = self::leb128($wasm, $at);
            if ($id === $section) {
                return [$at, $at + $size];
            }
            $at += $size;
        }

        return null;
    }

    /**
     * An unsigned LEB128 u32 at $at, which moves past it (past all of a longer
     * LEB128, such as a u64 or an s33). A value that does not fit a PHP int
     * (2^31 and up on 32-bit PHP) only reads as one past the end: such a
     * module is malformed or too large, and fails later.
     */
    private static function leb128(string $wasm, int &$at): int
    {
        $value = 0;
        for ($shift = 0; $at < strlen($wasm); $shift += 7) {
            $byte = ord($wasm[$at++]);
            if ($shift < 35) {
                $value |= ($byte & 0x7F) << $shift;
            }
            if ($byte < 0x80) {
                break;
            }
        }

        return $value >= 0 ? $value : \PHP_INT_MAX;
    }
}
