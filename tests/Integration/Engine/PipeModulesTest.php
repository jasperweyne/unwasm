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

namespace UnWasm\Tests\Integration\Engine;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnWasm\Engine\PipeModules;
use UnWasm\Tests\Wabt;

/** The thunks module PipeModules generates is what wabt makes of its text. */
#[CoversClass(PipeModules::class)]
final class PipeModulesTest extends TestCase
{
    /** @return iterable<string, array{array<string, array{list<string>, list<string>}>, list<string>}> */
    public static function functions(): iterable
    {
        yield 'the instance tests' => [ModuleInstanceTestCase::FUNCTIONS, ModuleInstanceTestCase::MEMORIES];
        yield 'none' => [[], []];
        yield 'no functions, the memory' => [[], ['memory']];
        yield 'the types of call and copy, names to escape' => [['f' => [['i32'], []], 'g' => [array_fill(0, 5, 'i32'), []], "a\"b\u{e9}" => [['f64', 'f64'], ['i64']]], ['memory', "m\"\u{e9}", 'third']];
        yield 'many parameters and results' => [['big' => [array_fill(0, 200, 'i64'), array_fill(0, 100, 'f32')]], ['memory']];
    }

    /**
     * @param array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                     $memories
     */
    #[DataProvider('functions')]
    public function testGeneratesTheThunksModuleOfItsText(array $functions, array $memories): void
    {
        self::assertSame(bin2hex(Wabt::tests()->wat2wasm(self::text($functions, $memories))), bin2hex(PipeModules::thunks($functions, $memories)));
    }

    public function testRefusesOtherTypes(): void
    {
        $this->expectExceptionMessage("unsupported type in the signature of 'f': i32, i64, f32 or f64");
        PipeModules::thunks(['f' => [['v128'], []]]);
    }

    public function testRefusesTooManyParameters(): void
    {
        $this->expectExceptionMessage("'f' has too many parameters or results: at most 8064 and 125");
        PipeModules::thunks(['f' => [[], array_fill(0, 126, 'i32')]]);
    }

    /**
     * The thunks module in the text format, as PipeModules documents it.
     *
     * @param array<string, array{list<string>, list<string>}> $functions
     * @param list<string>                                     $memories
     */
    private static function text(array $functions, array $memories): string
    {
        $own = count($memories);
        $types = [];
        $string = static fn (string $s): string => '"'.preg_replace_callback('/[^\x20-\x7e]|["\\\\]/', static fn (array $m): string => sprintf('\\%02x', ord($m[0])), $s).'"';
        $imports = $cases = '';
        $i = 0;
        foreach ($functions as $name => [$params, $results]) {
            // @phpstan-ignore cast.useless (PHP keeps a numeric-string key as an int)
            $imports .= sprintf("  (import \"lib\" %s (func (type %d)))\n", $string((string) $name), self::type($types, $params, $results));
            $case = '';
            foreach ($params as $j => $t) {
                $case .= sprintf(' i32.const %d %s.load %d', 1024 + 8 * $j, $t, $own);
            }
            $case .= " call $i";
            foreach (array_reverse($results, true) as $j => $t) {
                $local = ['i32' => 1, 'i64' => 2, 'f32' => 3, 'f64' => 4][$t];
                $case .= sprintf(' local.set %d i32.const %d local.get %d %s.store %d', $local, 17 + 8 * $j, $local, $t, $own);
            }
            $cases .= "    end\n   $case return\n";
            ++$i;
        }
        $call = self::type($types, ['i32'], []);
        $copy = self::type($types, array_fill(0, 5, 'i32'), []);
        $copies = '';
        foreach ($memories as $k => $name) {
            $imports .= sprintf("  (import \"lib\" %s (memory 0))\n", $string($name));
            $copies .= "    end\n    local.get 1 if local.get 2 local.get 3 local.get 4 memory.copy $k $own"
                ." else local.get 3 local.get 2 local.get 4 memory.copy $own $k end return\n";
        }
        $typeDefs = implode('', array_map(static fn (string $t): string => "  (type $t)\n", $types));
        $dispatch = static fn (int $count, string $cases): string => str_repeat("    block\n", $count + 1)
            .'    local.get 0 br_table '.implode(' ', range(0, $count))."\n".$cases."    end\n    unreachable)\n";

        return "(module\n$typeDefs$imports"
            ."  (memory 2)\n"
            .sprintf("  (export \"call\" (func %d))\n  (export \"copy\" (func %d))\n  (export \"memory\" (memory %d))\n", $i, $i + 1, $own)
            ."  (func (type $call) (local i32 i64 f32 f64)\n".$dispatch($i, $cases)
            ."  (func (type $copy)\n".$dispatch($own, $copies).")\n";
    }

    /**
     * The index of a function type, added to the types when it is new.
     *
     * @param list<string> $types
     * @param list<string> $params
     * @param list<string> $results
     */
    private static function type(array &$types, array $params, array $results): int
    {
        $type = sprintf('(func (param %s) (result %s))', implode(' ', $params), implode(' ', $results));
        $index = array_search($type, $types, true);

        return false !== $index ? $index : array_push($types, $type) - 1;
    }
}
