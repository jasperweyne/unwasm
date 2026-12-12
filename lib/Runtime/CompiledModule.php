<?php

/*
 * Copyright 2021-2026 Jasper Weyne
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

use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Extern\GlobalVar;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Extern\Table;
use UnWasm\Runtime\Extern\Tag;

/**
 * Base class of every generated module. An object of a generated class is one
 * instance of that module; a Linker resolves its imports.
 *
 * The runtime (UnWasm\Runtime, and UnWasm\Wasi for WASI programs) is all that
 * generated code needs, so it is a package of its own,
 * jasperweyne/unwasm-runtime: a project that ships precompiled classes needs
 * nothing else.
 *
 * Generated classes define the constants below, a constructor taking the
 * resolved imports (in import order), funcRef() and runStart(). Values are:
 *
 * - i32: an int; i64: an int, or two ints on the int32 target (see
 *   {@see Target} and {@see FuncRef});
 * - f32, f64: a float, an f32 rounded to single precision after every operation
 *   unless compiled with fast f32. NaN payloads survive: an f32 payload travels
 *   in the f64 payload, and F32::fromBits()/toBits() convert NaNs by hand, as
 *   the CPU would quieten a signalling NaN;
 * - v128: a 16-byte string, the bytes it has in memory (see {@see Math\V128});
 * - funcref: a FuncRef or null; externref: any PHP value, null for null;
 * - anyref and its subtypes: a Gc\GcStruct, a Gc\GcArray, an int (i31) or a
 *   Gc\HostRef (an externref converted to any);
 * - exnref: the thrown Exception\WasmException.
 */
abstract class CompiledModule implements Instance
{
    /**
     * Version of the contract between generated code and this runtime that the
     * class was compiled for: the runtime classes and methods it calls, the
     * constants it declares and the value representations it assumes. Classes
     * from before versioning inherit 0.
     *
     * A change older classes do not fit raises the compiler's CODE_VERSION and
     * MAX_CODE_VERSION; MIN_CODE_VERSION rises only when the runtime drops the
     * old contract. Additions older classes do not notice need no new version.
     */
    public const CODE_VERSION = 0;

    final public const MIN_CODE_VERSION = 1;

    final public const MAX_CODE_VERSION = 1;

    public const TARGET = 'int64';

    /**
     * The supertypes of the module's types that have any (see {@see Types}).
     *
     * @var array<string, array<string, true>>
     */
    public const TYPES = [];

    /**
     * @var list<array{string, string, string, mixed}> module, name, kind, type
     */
    public const IMPORTS = [];

    /** @var array<string, array{string, int}> name => kind, index */
    public const EXPORTS = [];

    /** @var array<int, FuncRef> function index => reference */
    protected array $refs = [];

    /** @var array<string, true> the chunk class prefixes loadChunks() serves */
    private static array $chunkPrefixes = [];

    /** @param list<FuncRef|Memory|Table|GlobalVar|Tag> $imports */
    abstract public function __construct(array $imports);

    /** The reference for a function index (imported or defined). */
    abstract protected function funcRef(int $index): FuncRef;

    /** Runs the start function, if the module has one. */
    abstract protected function runStart(): void;

    /**
     * Throws a LinkException unless this runtime runs the class's generated
     * code version.
     *
     * @param class-string<CompiledModule> $class
     */
    final public static function assertCodeVersion(string $class): void
    {
        $version = $class::CODE_VERSION;
        if (!is_int($version) || $version < self::MIN_CODE_VERSION || $version > self::MAX_CODE_VERSION) {
            throw new LinkException(sprintf('%s is generated code version %s; this runtime runs versions %d to %d: recompile the module with a matching compiler', $class, is_int($version) ? $version : get_debug_type($version), self::MIN_CODE_VERSION, self::MAX_CODE_VERSION));
        }
    }

    /** Runs the module's start function (called once, after construction). */
    public function start(): void
    {
        self::guard(fn () => $this->runStart());
    }

    public function export(string $name): FuncRef|Memory|Table|GlobalVar|Tag|null
    {
        if (!isset(static::EXPORTS[$name])) {
            return null;
        }
        [$kind, $index] = static::EXPORTS[$name];

        $value = match ($kind) {
            'func' => $this->funcRef($index),
            'memory' => $this->{"mem$index"},
            'table' => $this->{"tab$index"},
            'global' => $this->{"glob$index"},
            'tag' => $this->{"tag$index"},
            default => null,
        };
        assert(null === $value || $value instanceof FuncRef || $value instanceof Memory || $value instanceof Table || $value instanceof GlobalVar || $value instanceof Tag);

        return $value;
    }

    public function invoke(string $name, mixed ...$args): mixed
    {
        $ref = $this->export($name);
        if (!$ref instanceof FuncRef) {
            throw new \InvalidArgumentException("No exported function named '$name'");
        }

        return self::call($ref, array_values($args));
    }

    /**
     * Calls a function reference from the host, translating PHP arithmetic
     * errors into traps and restoring the stack budget afterwards.
     *
     * @param list<mixed> $args
     */
    public static function call(FuncRef $ref, array $args): mixed
    {
        return self::guard(fn () => ($ref->abi(false))(...$args));
    }

    private static function guard(\Closure $fn): mixed
    {
        $used = CallStack::$used;
        try {
            return $fn();
        } catch (\DivisionByZeroError) {
            throw Trap::divideByZero();
        } catch (\ArithmeticError) {
            throw Trap::integerOverflow();
        } catch (\Error $e) {
            // the C stack limit of PHP >= 8.3 (zend.max_allowed_stack_size):
            // only catches recursion through internal callbacks (array_map) or
            // under an extension that hooks the executor (Xdebug)
            if (str_contains($e->getMessage(), 'Maximum call stack size')) {
                throw Trap::callStackExhausted();
            }
            throw $e;
        } finally {
            CallStack::$used = $used;
        }
    }

    /**
     * Resolves the callee of a call_indirect.
     *
     * @param bool $split the caller uses the split calling convention (see
     *                    {@see FuncRef})
     */
    protected static function callIndirect(Table $table, int $index, string $type, bool $split): \Closure
    {
        return self::indirectRef($table, $index, $type)->abi($split);
    }

    /** The checked callee of a call_indirect or return_call_indirect. */
    protected static function indirectRef(Table $table, int $index, string $type): FuncRef
    {
        if ($index < 0 || $index >= count($table->elements)) {
            throw Trap::undefinedElement();
        }
        $ref = $table->elements[$index];
        if (!$ref instanceof FuncRef) {
            throw Trap::uninitializedElement();
        }
        if ($ref->type !== $type && !isset(Types::$supers[$ref->type][$type])) {
            throw Trap::indirectCallTypeMismatch();
        }

        return $ref;
    }

    /**
     * The callable for a tail call to a reference: its body when it makes tail
     * calls itself and uses the caller's calling convention, so the caller's
     * trampoline continues with its tail calls.
     */
    protected static function tailTarget(FuncRef $ref, bool $split): \Closure
    {
        return null !== $ref->tail && $ref->split === $split ? $ref->tail : $ref->abi($split);
    }

    /**
     * Loads the chunk classes of a module compiled to a directory (`{Class}ChunkN`,
     * from `{Class}ChunkN.php` next to the class) when a function in one is
     * first called, with an autoloader registered once per module class.
     *
     * @param string $prefix the chunk classes' names without the number
     * @param string $path   their files' paths without the number and `.php`
     */
    final protected static function loadChunks(string $prefix, string $path): void
    {
        if (isset(self::$chunkPrefixes[$prefix])) {
            return;
        }
        self::$chunkPrefixes[$prefix] = true;
        spl_autoload_register(static function (string $class) use ($prefix, $path): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            // only chunk numbers: class_exists() passes any string
            $chunk = substr($class, strlen($prefix));
            if (1 === preg_match('/^\d+$/D', $chunk)) {
                require $path.$chunk.'.php';
            }
        });
    }

    /** Copies a data segment into memory (bounds already checked). */
    protected static function writeData(Memory $memory, int $offset, string $data): void
    {
        $memory->bytes = substr_replace($memory->bytes, $data, $offset, strlen($data));
    }
}
