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

namespace UnWasm\Tests\Unit\Engine;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnWasm\Engine\Module;

#[CoversClass(Module::class)]
final class ModuleTest extends TestCase
{
    private const HEADER = "\0asm\x01\0\0\0";

    /** The import of thread-spawn (type 0), as encoded. */
    private const SPAWN = "\x04wasi\x0cthread-spawn\x00\x00";

    public function testReadsWhetherAModuleIsACommand(): void
    {
        self::assertTrue(Module::isCommand(self::HEADER.self::section(7, "\x01\x06_start\x00\x00")));
        self::assertFalse(Module::isCommand(self::HEADER.self::section(7, "\x01\x06_start\x02\x00")), 'a memory');
        self::assertFalse(Module::isCommand(self::HEADER.self::section(2, "\x01".self::SPAWN)));
        self::assertTrue(Module::isCommand('(module (func (export "_start")))'));
        self::assertFalse(Module::isCommand('(module ;; (export "_start")'."\n)"));
    }

    public function testReadsWhetherAModuleSpawnsThreads(): void
    {
        $type = self::section(1, "\x01\x60\x01\x7f\x01\x7f");
        self::assertTrue(Module::spawnsThreads(self::HEADER.$type.self::section(2, "\x01".self::SPAWN)));
        self::assertTrue(Module::spawnsThreads(self::HEADER.$type.self::section(2, "\x02\x03env\x01f\x00\x00".self::SPAWN)), 'a later import');
        self::assertFalse(Module::spawnsThreads(self::HEADER.$type.self::section(2, "\x01\x04wasi\x0cthread-spawn\x02\x00\x01")), 'a memory');
        // the names elsewhere: an export, a data segment
        self::assertFalse(Module::spawnsThreads(self::HEADER.self::section(7, "\x01\x0cthread-spawn\x00\x00")));
        self::assertFalse(Module::spawnsThreads(self::HEADER.self::section(11, "\x01\x00\x41\x00\x0b\x14".self::SPAWN)));

        self::assertTrue(Module::spawnsThreads('(module (import "wasi" "thread-spawn" (func (param i32) (result i32))))'));
        self::assertTrue(Module::spawnsThreads('(module (func $spawn (import "wasi"  "thread-spawn") (param i32) (result i32)))'));
        self::assertFalse(Module::spawnsThreads('(module ;; (import "wasi" "thread-spawn")'."\n)"));
    }

    public function testReadsTheExportedFunctionsOfNumbers(): void
    {
        // types: a rec group of a struct (a mutable i8) and a final subtype
        // (func (param i64 f64) (result f32)); an array of (ref null 0);
        // (func (param v128)); (func (result i32))
        $types = self::section(1, "\x04\x4e\x02\x5f\x01\x78\x01\x4f\x00\x60\x02\x7e\x7c\x01\x7d\x5e\x63\x00\x00\x60\x01\x7b\x00\x60\x00\x01\x7f");
        // a table, a memory, a memory64 (a long LEB128), a global of (ref 0),
        // a tag, then function 0 (type 1)
        $imports = self::section(2, "\x06\x03env\x01t\x01\x70\x01\x01\x02\x03env\x01m\x02\x00\x01\x03env\x01w\x02\x05\x80\x80\x80\x80\x80\x01\x01"
            ."\x03env\x01g\x03\x64\x00\x00\x03env\x01x\x04\x00\x03\x03env\x01f\x00\x01");
        // functions 1 (type 3) and 2 (type 4)
        $functions = self::section(3, "\x02\x03\x04");
        $exports = self::section(7, "\x04\x01f\x00\x00\x01v\x00\x01\x01n\x00\x02\x01m\x02\x00");

        self::assertSame(['f' => [['i64', 'f64'], ['f32']], 'n' => [[], ['i32']]], Module::functions(self::HEADER.$types.$imports.$functions.$exports));
        self::assertSame([], Module::functions(self::HEADER), 'no exports');
        self::assertSame([], Module::functions(self::HEADER.self::section(7, "\xff\xff\xff\xff\x0f")), 'cut short');

        $this->expectException(\InvalidArgumentException::class);
        Module::functions('(module (func (export "f")))');
    }

    private static function section(int $id, string $contents): string
    {
        return chr($id).chr(strlen($contents)).$contents;
    }
}
