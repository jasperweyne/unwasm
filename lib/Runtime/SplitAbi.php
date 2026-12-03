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

use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Math\Target32\I64;

/**
 * Adapters between the two calling conventions for functions with i64
 * parameters or results (see {@see FuncRef}).
 *
 * @internal
 */
final class SplitAbi
{
    /**
     * The parameter and result type characters of a function type key:
     * "<params>:<results>", with a "#<hash>" suffix for types that need one
     * (see {@see Types}).
     *
     * @return array{string, string}
     */
    public static function signature(string $type): array
    {
        $hash = strpos($type, '#');
        $parts = explode(':', false === $hash ? $type : substr($type, 0, $hash), 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    /** A split-convention callable for a host-form function. */
    public static function toSplit(FuncRef $ref): \Closure
    {
        [$params, $results] = self::signature($ref->type);
        $fn = $ref->fn;

        return static function (mixed ...$args) use ($fn, $params, $results): mixed {
            $result = $fn(...self::joinValues($params, array_values($args)));
            if ('I' === $results) {
                $value = self::toPair($result);
                I64::$regHi = $value->hi;

                return $value->lo;
            }
            if (strlen($results) < 2) {
                return $result;
            }
            assert(is_array($result));

            return self::splitValues($results, array_values($result));
        };
    }

    /** A host-form callable for a split-convention function. */
    public static function fromSplit(FuncRef $ref): \Closure
    {
        [$params, $results] = self::signature($ref->type);
        $fn = $ref->fn;

        return static function (mixed ...$args) use ($fn, $params, $results): mixed {
            $result = $fn(...self::splitValues($params, array_values($args)));
            if ('I' === $results) {
                return I64::host(new I64(self::int($result), I64::$regHi));
            }
            if (strlen($results) < 2) {
                return $result;
            }
            assert(is_array($result));

            return self::joinValues($results, array_values($result));
        };
    }

    /**
     * Values of the given types in host form, with every i64 split into its
     * halves.
     *
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    public static function splitValues(string $types, array $values): array
    {
        $split = [];
        foreach (str_split($types) as $i => $type) {
            if ('I' === $type) {
                $value = self::toPair($values[$i]);
                $split[] = $value->lo;
                $split[] = $value->hi;
            } else {
                $split[] = $values[$i];
            }
        }

        return $split;
    }

    /**
     * Split values of the given types (every i64 as two ints) in host form.
     *
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    public static function joinValues(string $types, array $values): array
    {
        $joined = [];
        $k = 0;
        foreach (str_split($types) as $type) {
            if ('I' === $type) {
                $joined[] = I64::host(new I64(self::int($values[$k]), self::int($values[$k + 1])));
                $k += 2;
            } else {
                $joined[] = $values[$k++];
            }
        }

        return $joined;
    }

    /** An i64 in host form (int, I64 or decimal string) as an I64. */
    public static function toPair(mixed $value): I64
    {
        return match (true) {
            $value instanceof I64 => $value,
            is_int($value) => I64::fromInt($value),
            is_string($value) => I64::fromString($value),
            default => throw new \TypeError('i64 value expected, got '.get_debug_type($value)),
        };
    }

    private static function int(mixed $value): int
    {
        assert(is_int($value));

        return $value;
    }
}
