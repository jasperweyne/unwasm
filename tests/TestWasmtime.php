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

namespace UnWasm\Tests;

use PHPUnit\Framework\Assert;
use Symfony\Component\HttpClient\Psr18Client;
use UnWasm\Engine\Wasmtime\DownloadException;
use UnWasm\Engine\Wasmtime\Wasmtime;

/**
 * Wasmtime for the tests: the newest release installed in var/, else the latest,
 * downloaded on first use ($UNWASM_TESTS_WASMTIME_VERSION pins a version);
 * skips the test where it cannot be downloaded or Wasmtime has no build for the
 * host.
 */
final class TestWasmtime
{
    private static ?Wasmtime $instance = null;

    public static function get(): Wasmtime
    {
        if (null !== self::$instance) {
            return self::$instance;
        }
        if (!function_exists('proc_open')) {
            Assert::markTestSkipped('processes cannot be started');
        }
        if (null === Wasmtime::hostPlatform()) {
            Assert::markTestSkipped('Wasmtime has no build for this host');
        }
        try {
            return self::$instance = Wasmtime::install($http = new Psr18Client(), $http, TestWorkspace::get(), getenv('UNWASM_TESTS_WASMTIME_VERSION') ?: null);
        } catch (DownloadException $e) {
            Assert::markTestSkipped($e->getMessage());
        }
    }
}
