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

namespace UnWasm\Runtime\Exception;

/**
 * A WebAssembly trap: execution was aborted, as defined by the specification.
 *
 * Messages follow the wording of the official testsuite.
 */
final class Trap extends \RuntimeException
{
    public static function unreachable(): self
    {
        return new self('unreachable');
    }

    public static function memoryOutOfBounds(): self
    {
        return new self('out of bounds memory access');
    }

    public static function tableOutOfBounds(): self
    {
        return new self('out of bounds table access');
    }

    public static function divideByZero(): self
    {
        return new self('integer divide by zero');
    }

    public static function integerOverflow(): self
    {
        return new self('integer overflow');
    }

    public static function invalidConversion(): self
    {
        return new self('invalid conversion to integer');
    }

    public static function undefinedElement(): self
    {
        return new self('undefined element');
    }

    public static function uninitializedElement(): self
    {
        return new self('uninitialized element');
    }

    public static function indirectCallTypeMismatch(): self
    {
        return new self('indirect call type mismatch');
    }

    public static function nullReference(): self
    {
        return new self('null reference');
    }

    public static function nullFunctionReference(): self
    {
        return new self('null function reference');
    }

    public static function nullStructReference(): self
    {
        return new self('null structure reference');
    }

    public static function nullArrayReference(): self
    {
        return new self('null array reference');
    }

    public static function nullI31Reference(): self
    {
        return new self('null i31 reference');
    }

    public static function nullExceptionReference(): self
    {
        return new self('null exception reference');
    }

    public static function castFailure(): self
    {
        return new self('cast failure');
    }

    public static function arrayOutOfBounds(): self
    {
        return new self('out of bounds array access');
    }

    public static function callStackExhausted(): self
    {
        return new self('call stack exhausted');
    }

    /** An atomic access at an address that is not a multiple of its size. */
    public static function unalignedAtomic(): self
    {
        return new self('unaligned atomic');
    }

    public static function waitOnUnsharedMemory(): self
    {
        return new self('expected shared memory');
    }

    /**
     * Every thread waits, none with a timeout: nothing can end the waits,
     * where a native runtime would hang.
     */
    public static function deadlock(): self
    {
        return new self('deadlock: every thread waits without a timeout');
    }
}
