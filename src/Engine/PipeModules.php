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

/**
 * The modules a PipeModuleInstance process runs next to the module ("lib"):
 *
 * - the thunks module, generated for the functions and memories PHP declares
 *   (thunks()): it imports them from "lib", owns the driver's memory, and
 *   exports `call(index)`, `copy(memory, ...)` and `memory`;
 * - the driver (driver(), built from pipe-driver.wat), a WASI command importing
 *   from "thunks", which serves the requests.
 *
 * Wasm cannot call a function of any signature, nor name a memory by a runtime
 * index, so the per-function and per-memory part is generated, and the rest is
 * the same everywhere.
 */
final class PipeModules
{
    private const VALTYPE = ['i32' => "\x7f", 'i64' => "\x7e", 'f32' => "\x7d", 'f64' => "\x7c"];

    /** Their load and store opcodes, and natural alignment (log2). */
    private const ACCESS = ['i32' => [0x28, 0x36, 2], 'i64' => [0x29, 0x37, 3], 'f32' => [0x2A, 0x38, 2], 'f64' => [0x2B, 0x39, 3]];

    /** The local of each type in `call` (0 is its parameter). */
    private const LOCAL = ['i32' => 1, 'i64' => 2, 'f32' => 3, 'f64' => 4];

    /**
     * The most parameters and results of a function: what the driver's memory
     * has room for.
     */
    private const MAX_PARAMS = 8064;

    private const MAX_RESULTS = 125;

    /**
     * @throws \RuntimeException when it is not built
     */
    public static function driver(): string
    {
        $driver = @file_get_contents(self::driverPath());

        return false !== $driver ? $driver : throw new \RuntimeException('the driver of PipeModuleInstance is not built: run `composer build:driver`');
    }

    public static function driverPath(): string
    {
        return dirname(__DIR__, 2).'/var/driver/pipe-driver.wasm';
    }

    public static function driverSource(): string
    {
        return __DIR__.'/pipe-driver.wat';
    }

    /**
     * The thunks module (binary format) for the functions and memories: their
     * imports from "lib" (the functions one type each, deduplicated; the
     * memories at indices 0 to n-1), the driver's memory (index n, two pages),
     * and two functions that branch on their first parameter: `call(index)`, to
     * a case that loads the arguments from 1024, calls the function and stores
     * the results from 17 (8 bytes apart), and
     * `copy(memory, toLib, libOffset, ownOffset, length)`, to a case that
     * copies between that memory and the driver's.
     *
     * @param array<string, array{list<string>, list<string>}> $functions
     *                                                                    name => [parameter types, result types], of i32, i64, f32 and f64
     * @param list<string>                                     $memories  the export names of the memories
     *
     * @throws \InvalidArgumentException for another type, or too many
     *                                   parameters or results
     */
    public static function thunks(array $functions, array $memories = ['memory']): string
    {
        $own = count($memories);
        /** @var array<string, int> $types encoded => index */
        $types = [];
        $imports = $cases = [];
        foreach ($functions as $name => [$params, $results]) {
            if ([] !== array_diff([...$params, ...$results], array_keys(self::VALTYPE))) {
                throw new \InvalidArgumentException("unsupported type in the signature of '$name': i32, i64, f32 or f64");
            }
            if (count($params) > self::MAX_PARAMS || count($results) > self::MAX_RESULTS) {
                throw new \InvalidArgumentException(sprintf("'%s' has too many parameters or results: at most %d and %d", $name, self::MAX_PARAMS, self::MAX_RESULTS));
            }
            $type = "\x60".self::vector(array_map(static fn (string $t): string => self::VALTYPE[$t], $params))
                .self::vector(array_map(static fn (string $t): string => self::VALTYPE[$t], $results));
            // @phpstan-ignore cast.useless (PHP keeps a numeric-string key as an int)
            $imports[] = self::name('lib').self::name((string) $name)."\x00".self::u32($types[$type] ??= count($types));
            $code = '';
            foreach ($params as $j => $t) {
                $code .= "\x41".self::s32(1024 + 8 * $j).self::access(self::ACCESS[$t][0], $t, $own);
            }
            $code .= "\x10".self::u32(count($cases));
            foreach (array_reverse($results, true) as $j => $t) {
                $local = chr(self::LOCAL[$t]);
                $code .= "\x21$local\x41".self::s32(17 + 8 * $j)."\x20$local".self::access(self::ACCESS[$t][1], $t, $own);
            }
            $cases[] = $code."\x0f";
        }
        $call = $types["\x60\x01\x7f\x00"] ??= count($types);
        $copy = $types["\x60\x05\x7f\x7f\x7f\x7f\x7f\x00"] ??= count($types);
        $copies = [];
        foreach ($memories as $k => $name) {
            $imports[] = self::name('lib').self::name($name)."\x02\x00\x00";
            // if toLib: memory.copy k own (libOffset, ownOffset, length), else
            // memory.copy own k (ownOffset, libOffset, length)
            $copies[] = "\x20\x01\x04\x40\x20\x02\x20\x03\x20\x04\xfc\x0a".self::u32($k).self::u32($own)
                ."\x05\x20\x03\x20\x02\x20\x04\xfc\x0a".self::u32($own).self::u32($k)."\x0b\x0f";
        }
        $count = count($cases);
        $callBody = self::vector(["\x01\x7f", "\x01\x7e", "\x01\x7d", "\x01\x7c"]).self::dispatch($cases);
        $copyBody = self::vector([]).self::dispatch($copies);

        return "\0asm\x01\0\0\0"
            .self::section(1, self::vector(array_keys($types)))
            .([] === $imports ? '' : self::section(2, self::vector($imports)))
            .self::section(3, self::vector([self::u32($call), self::u32($copy)]))
            .self::section(5, self::vector(["\x00\x02"]))
            .self::section(7, self::vector([
                self::name('call')."\x00".self::u32($count),
                self::name('copy')."\x00".self::u32($count + 1),
                self::name('memory')."\x02".self::u32($own),
            ]))
            .self::section(10, self::vector([self::u32(strlen($callBody)).$callBody, self::u32(strlen($copyBody)).$copyBody]));
    }

    /**
     * A body that branches on its first parameter to one of the cases (each
     * ending in a return), else traps: block $unknown, a block per case,
     * br_table on the index; each case follows the end of its block.
     *
     * @param list<string> $cases encoded
     */
    private static function dispatch(array $cases): string
    {
        $count = count($cases);

        return str_repeat("\x02\x40", $count + 1)."\x20\x00\x0e".self::vector(array_map(self::u32(...), $count > 0 ? range(0, $count - 1) : []))
            .self::u32($count)."\x0b".implode("\x0b", $cases).($count > 0 ? "\x0b" : '')."\x00\x0b";
    }

    /**
     * A load or store of the driver's memory ($own: its index, explicit only
     * past 0).
     */
    private static function access(int $opcode, string $type, int $own): string
    {
        $align = self::ACCESS[$type][2];

        return chr($opcode).(0 === $own ? chr($align) : chr($align | 0x40).self::u32($own))."\x00";
    }

    private static function section(int $id, string $contents): string
    {
        return chr($id).self::u32(strlen($contents)).$contents;
    }

    /** @param list<string> $items encoded */
    private static function vector(array $items): string
    {
        return self::u32(count($items)).implode('', $items);
    }

    private static function name(string $name): string
    {
        return self::u32(strlen($name)).$name;
    }

    /** Unsigned LEB128, of a value below 2^31 (any PHP int size). */
    private static function u32(int $value): string
    {
        $bytes = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $bytes .= chr(0 !== $value ? $byte | 0x80 : $byte);
        } while (0 !== $value);

        return $bytes;
    }

    /** Signed LEB128, of a value from 0 below 2^31. */
    private static function s32(int $value): string
    {
        $bytes = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $done = 0 === $value && ($byte & 0x40) === 0;
            $bytes .= chr($done ? $byte : $byte | 0x80);
        } while (!$done);

        return $bytes;
    }
}
