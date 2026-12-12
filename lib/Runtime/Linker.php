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
use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Extern\GlobalVar;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\Extern\Table;
use UnWasm\Runtime\Extern\Tag;
use UnWasm\Runtime\Math\Target32\I64;

/**
 * Resolves imports and instantiates compiled modules. Imports come from single
 * host values (define()) or from registered instances: compiled modules and
 * host modules alike (register()).
 */
final class Linker
{
    /** @var array<string, array<string, FuncRef|Memory|Table|GlobalVar|Tag>> */
    private array $definitions = [];

    /** @var array<string, Instance> */
    private array $instances = [];

    public function define(string $module, string $name, FuncRef|Memory|Table|GlobalVar|Tag $value): void
    {
        $this->definitions[$module][$name] = $value;
    }

    /**
     * Makes all exports of an instance importable under a module name. A
     * HostModule is told of every instance that imports from it.
     */
    public function register(string $module, Instance $instance): void
    {
        $this->instances[$module] = $instance;
        unset($this->definitions[$module]);
    }

    /**
     * Instantiates a compiled module class: resolves and type-checks its
     * imports, constructs it, tells the host modules it imports from, and runs
     * its start function.
     *
     * @template T of CompiledModule
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function instantiate(string $class): CompiledModule
    {
        CompiledModule::assertCodeVersion($class);
        $target = $class::TARGET;
        assert(is_string($target));
        $target = Target::from($target);
        Platform::host()->assertSupports($target);
        Types::register($class::TYPES);

        $imports = [];
        $hosts = [];
        foreach ($class::IMPORTS as [$module, $name, $kind, $type]) {
            $value = $this->resolve($module, $name)
                ?? throw new LinkException("unknown import: $module.$name");
            if (!self::matches($kind, $type, $value)) {
                throw new LinkException("incompatible import type: $module.$name");
            }
            $imports[] = $value instanceof GlobalVar ? self::adaptGlobal($value, $target, "$module.$name") : $value;
            $host = $this->instances[$module] ?? null;
            if ($host instanceof HostModule && !isset($this->definitions[$module][$name])) {
                $hosts[$module] = $host;
            }
        }

        $instance = new $class($imports);
        foreach ($hosts as $host) {
            $host->linked($instance);
        }
        $instance->start();

        return $instance;
    }

    private function resolve(string $module, string $name): FuncRef|Memory|Table|GlobalVar|Tag|null
    {
        if (isset($this->definitions[$module][$name])) {
            return $this->definitions[$module][$name];
        }

        return isset($this->instances[$module]) ? $this->instances[$module]->export($name) : null;
    }

    /**
     * An i64 global holds an int on the int64 target and an I64 on the int32
     * target. An immutable global in the other form is copied in the form the
     * importing module needs; a mutable one cannot be shared.
     */
    private static function adaptGlobal(GlobalVar $global, Target $target, string $import): GlobalVar
    {
        if ('I' !== $global->type) {
            return $global;
        }
        $split = Target::Int32 === $target;
        if ($split === $global->value instanceof I64) {
            return $global;
        }
        if ($global->mutable) {
            throw new LinkException("incompatible import type: $import (mutable i64 global of another target)");
        }
        $value = SplitAbi::toPair($global->value);

        return new GlobalVar('I', false, $split ? $value : $value->toInt());
    }

    private static function matches(string $kind, mixed $type, FuncRef|Memory|Table|GlobalVar|Tag $value): bool
    {
        switch ($kind) {
            case 'func':
                assert(is_string($type));

                return $value instanceof FuncRef && Types::sub($value->type, $type);
            case 'memory':
                assert(is_array($type));
                [$min, $max, $is64, $shared] = $type;

                return $value instanceof Memory
                    && $value->is64 === $is64
                    && $value->shared === $shared
                    && $value->size() >= $min
                    && (null === $max || (null !== $value->maximum && $value->maximum <= $max));
            case 'table':
                assert(is_array($type));
                [$elemType, $min, $max, $is64] = $type;

                return $value instanceof Table
                    && $value->is64 === $is64
                    && $value->type === $elemType
                    && $value->size() >= $min
                    && (null === $max || (null !== $value->maximum && $value->maximum <= $max));
            case 'global':
                assert(is_array($type));
                [$valType, $mutable] = $type;

                // a mutable global's type must match exactly, an immutable
                // one's may be a subtype
                return $value instanceof GlobalVar
                    && is_string($valType)
                    && $value->mutable === $mutable
                    && ($mutable ? $value->type === $valType : Types::matches($value->type, $valType));
            case 'tag':
                return $value instanceof Tag && $value->type === $type;
            default:
                return false;
        }
    }
}
