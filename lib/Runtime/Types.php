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

/**
 * Runtime type information: subtyping between defined types, and between value
 * types.
 *
 * Defined types are identified by canonical keys, which the compiler gives
 * equal types of any modules: a signature such as 'iI:f' for a plain final
 * function type, otherwise '<signature>#<hash>', 'struct#<hash>' or
 * 'array#<hash>'. Value types are encoded as one character (i I f F v, and a
 * letter per abstract reference type: lower case nullable, upper case not), or
 * as '(ref null <key>)' / '(ref <key>)'.
 */
final class Types
{
    /**
     * The supertypes of every registered type that has any.
     *
     * @var array<string, array<string, true>>
     */
    public static array $supers = [];

    /**
     * Abstract heap types by letter, with the heap types they are subtypes of.
     */
    private const ABSTRACT = [
        'r' => ['r' => true],
        'e' => ['e' => true],
        'a' => ['a' => true],
        'q' => ['q' => true, 'a' => true],
        'j' => ['j' => true, 'q' => true, 'a' => true],
        's' => ['s' => true, 'q' => true, 'a' => true],
        'y' => ['y' => true, 'q' => true, 'a' => true],
        'w' => ['w' => true],
    ];

    /**
     * The bottom heap types, with the hierarchy (top letter) they belong to.
     */
    private const BOTTOM = ['n' => 'a', 'o' => 'r', 'x' => 'e', 'z' => 'w'];

    /**
     * Registers the supertypes of a module's types.
     *
     * @param array<string, array<string, true>> $types
     */
    public static function register(array $types): void
    {
        self::$supers += $types;
    }

    /** Whether the defined type $a is $b or a subtype of it. */
    public static function sub(string $a, string $b): bool
    {
        return $a === $b || isset(self::$supers[$a][$b]);
    }

    /**
     * Whether the value type $a is a subtype of $b (both encoded, see above).
     */
    public static function matches(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $x = self::ref($a);
        $y = self::ref($b);
        if (null === $x || null === $y || (!$y[0] && $x[0])) {
            return false;
        }

        return self::heapSub($x[1], $x[2], $y[1], $y[2]);
    }

    /**
     * A reference type as nullability, heap type (a lowercase letter or a
     * defined type key) and whether it is a defined type; null for a numeric or
     * vector type.
     *
     * @return array{bool, string, bool}|null
     */
    private static function ref(string $type): ?array
    {
        if (str_starts_with($type, '(ref null ')) {
            return [true, substr($type, 10, -1), true];
        }
        if (str_starts_with($type, '(ref ')) {
            return [false, substr($type, 5, -1), true];
        }
        if (1 !== strlen($type) || str_contains('iIfFv', $type)) {
            return null;
        }
        $lower = strtolower($type);

        return [$lower === $type, $lower, false];
    }

    /**
     * Whether heap type $a is a subtype of $b ($defA, $defB: defined types).
     */
    private static function heapSub(string $a, bool $defA, string $b, bool $defB): bool
    {
        if ($defA && $defB) {
            return self::sub($a, $b);
        }
        if ($defB) {
            // only a bottom type is below a defined type
            return isset(self::BOTTOM[$a]) && self::BOTTOM[$a] === self::top($b, true);
        }
        $topA = self::top($a, $defA);
        if (null === $topA || $topA !== self::top($b, false)) {
            return false;
        }
        if ($a === $b || (!$defA && isset(self::BOTTOM[$a]))) {
            return true;
        }
        // a defined type below an abstract one: by its kind's letter
        $letter = $defA ? self::kind($a) : $a;

        return isset(self::ABSTRACT[$letter][$b]);
    }

    /** The top letter of the hierarchy a heap type belongs to. */
    private static function top(string $heap, bool $defined): ?string
    {
        if ($defined) {
            return 'r' === self::kind($heap) ? 'r' : 'a';
        }
        if (isset(self::BOTTOM[$heap])) {
            return self::BOTTOM[$heap];
        }

        return match ($heap) {
            'r', 'e', 'w' => $heap,
            'a', 'q', 'j', 's', 'y' => 'a',
            default => null,
        };
    }

    /** The abstract letter of a defined type key: r, s or y. */
    private static function kind(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'struct#') => 's',
            str_starts_with($key, 'array#') => 'y',
            default => 'r',
        };
    }
}
