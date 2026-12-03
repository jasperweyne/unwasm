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

namespace UnWasm\Tests\Wast;

use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Gc\GcArray;
use UnWasm\Runtime\Gc\GcStruct;
use UnWasm\Runtime\Gc\HostRef;
use UnWasm\Runtime\Math\Target32\F32;
use UnWasm\Runtime\Math\Target32\F64;
use UnWasm\Runtime\Math\Target32\I32;
use UnWasm\Runtime\Math\Target32\I64;

/**
 * Script plan values: `[type, value]` lists, with floats given as bit patterns,
 * and expected-result patterns (including NaN classes and `either`).
 *
 * Plans hold no int outside the i32 range, so they load on 32-bit PHP: i64
 * values and f64 bit patterns are `[type, low half, high half]`, f32 bit
 * patterns are signed. i64 values are passed to and compared with functions in
 * host form: an int when it fits PHP's ints, else an I64.
 *
 * @internal
 */
final class Values
{
    /**
     * The PHP value of an argument.
     *
     * @param list<mixed> $arg
     */
    public static function argument(array $arg): mixed
    {
        return match ($arg[0]) {
            'i32' => Field::int($arg[1]),
            'i64' => I64::host(new I64(Field::int($arg[1]), Field::int($arg[2]))),
            'f32' => F32::fromBits(Field::int($arg[1])),
            'f64' => F64::fromBits(Field::int($arg[1]), Field::int($arg[2])),
            'ref.null' => null,
            // host references are represented by their number; inside the any
            // hierarchy they are wrapped (see HostRef)
            'ref.extern' => Field::int($arg[1]),
            'ref.host' => new HostRef(Field::int($arg[1])),
            // a 16-byte string
            'v128' => Field::string($arg[1]),
            default => throw new \RuntimeException('unsupported argument '.json_encode($arg)),
        };
    }

    /**
     * Whether a result of the given type character matches an expected pattern.
     *
     * @param list<mixed> $expected
     */
    public static function matches(array $expected, mixed $actual, string $type): bool
    {
        switch ($expected[0]) {
            case 'either':
                foreach (Field::list($expected[1]) as $option) {
                    if (self::matches(Field::list($option), $actual, $type)) {
                        return true;
                    }
                }

                return false;
            case 'i32':
                return 'i' === $type && $actual === $expected[1];
            case 'i64':
                if ('I' !== $type || !(is_int($actual) || $actual instanceof I64)) {
                    return false;
                }
                $actual = $actual instanceof I64 ? $actual : I64::fromInt($actual);

                return $actual->lo === $expected[1] && $actual->hi === $expected[2];
            case 'f32':
                if ('f' !== $type || !is_float($actual)) {
                    return false;
                }
                $bits = F32::toBits($actual);

                return match ($expected[1]) {
                    'nan:canonical' => ($bits & 0x7FFFFFFF) === 0x7FC00000,
                    'nan:arithmetic' => ($bits & 0x7FC00000) === 0x7FC00000,
                    default => $bits === $expected[1],
                };
            case 'f64':
                if ('F' !== $type || !is_float($actual)) {
                    return false;
                }
                $lo = F64::toBits($actual);
                $hi = I64::$regHi;

                return match ($expected[1]) {
                    'nan:canonical' => ($hi & 0x7FFFFFFF) === 0x7FF80000 && 0 === $lo,
                    'nan:arithmetic' => ($hi & 0x7FF80000) === 0x7FF80000,
                    default => $lo === $expected[1] && $hi === $expected[2],
                };
            case 'ref.null':
                return null === $actual;
            case 'ref.extern':
                return isset($expected[1]) ? $actual === $expected[1] : null !== $actual && !$actual instanceof FuncRef;
            case 'ref.func':
                return $actual instanceof FuncRef;
            case 'ref.host':
                return $actual instanceof HostRef && $actual->value === $expected[1];
            case 'ref.any':
                return null !== $actual;
            case 'ref.eq':
                return is_int($actual) || $actual instanceof GcStruct || $actual instanceof GcArray;
            case 'ref.i31':
                return is_int($actual);
            case 'ref.struct':
                return $actual instanceof GcStruct;
            case 'ref.array':
                return $actual instanceof GcArray;
            case 'v128':
                return 'v' === $type && is_string($actual) && 16 === strlen($actual) && self::matchesLanes($expected, $actual);
            default:
                return false;
        }
    }

    /**
     * Whether a v128 matches exact bytes or per-lane f32/f64 patterns.
     *
     * @param list<mixed> $expected
     */
    private static function matchesLanes(array $expected, string $actual): bool
    {
        if ('bytes' === $expected[1]) {
            return $actual === Field::string($expected[2]);
        }
        $f32 = 'f32x4' === $expected[1];
        foreach (Field::list($expected[2]) as $i => $pattern) {
            $bits = unpack($f32 ? 'V' : 'V2', $actual, $i * ($f32 ? 4 : 8));
            assert(is_array($bits) && is_int($bits[1]));
            $lane = $f32
                ? F32::fromBits(I32::fromU32($bits[1]))
                : F64::fromBits(I32::fromU32($bits[1]), I32::fromU32(Field::int($bits[2])));
            if (!self::matches(Field::list($pattern), $lane, $f32 ? 'f' : 'F')) {
                return false;
            }
        }

        return true;
    }

    /**
     * A readable form of an expected pattern.
     *
     * @param list<mixed> $expected
     */
    public static function describe(array $expected): string
    {
        if ('either' === $expected[0]) {
            $options = array_map(fn ($o) => self::describe(Field::list($o)), Field::list($expected[1]));

            return 'one of '.implode(', ', $options);
        }
        if ('v128' === $expected[0]) {
            return 'bytes' === $expected[1]
                ? 'v128:'.bin2hex(Field::string($expected[2]))
                : sprintf('v128:%s[%s]', Field::string($expected[1]), implode(' ', array_map(fn ($p) => self::describe(Field::list($p)), Field::list($expected[2]))));
        }
        $value = $expected[1] ?? '';
        if (is_int($value)) {
            $value = match ($expected[0]) {
                'i64' => (new I64($value, Field::int($expected[2])))->toString(),
                'f32' => '0x'.self::hex32($value),
                'f64' => '0x'.self::hex32(Field::int($expected[2])).self::hex32($value),
                default => $value,
            };
        }

        return sprintf('%s:%s', Field::string($expected[0]), is_scalar($value) ? (string) $value : json_encode($value));
    }

    /** A readable form of an actual result (floats with their bits). */
    public static function show(mixed $value, string $type): string
    {
        if ('F' === $type && is_float($value)) {
            $lo = F64::toBits($value);

            return sprintf('f64:0x%s%s (%s)', self::hex32(I64::$regHi), self::hex32($lo), var_export($value, true));
        }

        return match (true) {
            'f' === $type && is_float($value) => sprintf('f32:0x%s (%s)', self::hex32(F32::toBits($value)), var_export($value, true)),
            $value instanceof I64 => 'I:'.$value->toString(),
            'v' === $type && is_string($value) => 'v128:'.bin2hex($value),
            default => sprintf('%s:%s', $type, var_export($value, true)),
        };
    }

    /** Eight hex digits for a signed 32-bit int. */
    private static function hex32(int $v): string
    {
        // %X prints a negative int as unsigned at the host's int width
        return sprintf('%08X', \PHP_INT_SIZE === 8 ? $v & 0xFFFFFFFF : $v);
    }
}
