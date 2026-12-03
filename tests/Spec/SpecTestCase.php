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

namespace UnWasm\Tests\Spec;

use UnWasm\Tests\Wast\WastTestCase;

/**
 * The official WebAssembly core testsuite: the scripts of a tag of the spec
 * repository, checked out under tests/spec/<version>, with those of its custom
 * sections (test/custom: annotations, the name section, branch hints) as
 * custom/<section>/<script>.
 */
abstract class SpecTestCase extends WastTestCase
{
    /** The testsuite version: its directory under tests/spec. */
    private const VERSION = '3.0';

    public static function scripts(): iterable
    {
        // proposals merged into a version keep their scripts in a subdirectory
        // (simd/, gc/, ...); simd/meta holds generators
        foreach (parent::scripts() as $name => $script) {
            if (!str_starts_with($name, 'simd/meta/')) {
                yield $name => $script;
            }
        }
        $custom = dirname(static::scriptDir()).'/custom';
        $files = glob("$custom/*/*.wast") ?: [];
        sort($files);
        foreach ($files as $file) {
            yield 'custom/'.substr($file, strlen($custom) + 1, -strlen('.wast')) => [$file];
        }
    }

    protected static function scriptDir(): string
    {
        return dirname(__DIR__).'/spec/'.self::VERSION.'/test/core';
    }
}
