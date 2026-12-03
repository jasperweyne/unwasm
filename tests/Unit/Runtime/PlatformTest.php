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

namespace UnWasm\Tests\Unit\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnWasm\Runtime\Exception\UnsupportedPlatformException;
use UnWasm\Runtime\Platform;
use UnWasm\Runtime\Target;

#[CoversClass(Platform::class)]
#[CoversClass(Target::class)]
final class PlatformTest extends TestCase
{
    public function testDetectsHostIntegerSize(): void
    {
        $platform = Platform::host();

        self::assertSame(PHP_INT_SIZE, $platform->intSize);
        self::assertTrue($platform->ieee754, 'PHP floats should be IEEE-754 binary64');
    }

    public function testHostIsCached(): void
    {
        self::assertSame(Platform::host(), Platform::host());
    }

    public function testPortableTargetRunsOnHost(): void
    {
        self::assertTrue(Platform::host()->supports(Target::Int32));
    }

    public function testBestTargetMatchesHost(): void
    {
        $expected = PHP_INT_SIZE === 8 ? Target::Int64 : Target::Int32;

        self::assertSame($expected, Platform::host()->bestTarget());
    }

    /** @return iterable<string, array{int, Target, bool}> */
    public static function supportMatrix(): iterable
    {
        yield '64-bit host, int64 code' => [8, Target::Int64, true];
        yield '64-bit host, int32 code' => [8, Target::Int32, true];
        yield '32-bit host, int64 code' => [4, Target::Int64, false];
        yield '32-bit host, int32 code' => [4, Target::Int32, true];
    }

    #[DataProvider('supportMatrix')]
    public function testSupportMatrix(int $intSize, Target $target, bool $supported): void
    {
        $platform = self::platform(intSize: $intSize);

        self::assertSame($supported, $platform->supports($target));

        if (!$supported) {
            $this->expectException(UnsupportedPlatformException::class);
            $this->expectExceptionMessage('Recompile the module for target "int32"');
        }
        $platform->assertSupports($target);
    }

    public function testThirtyTwoBitHostFallsBackToPortableTarget(): void
    {
        self::assertSame(Target::Int32, self::platform(intSize: 4)->bestTarget());
    }

    public function testNonIeeeFloatsAreRejected(): void
    {
        $platform = self::platform(intSize: 8, ieee754: false);

        self::assertFalse($platform->supports(Target::Int32));
        $this->expectException(UnsupportedPlatformException::class);
        $platform->bestTarget();
    }

    private static function platform(int $intSize, bool $ieee754 = true): Platform
    {
        return new Platform(
            intSize: $intSize,
            ieee754: $ieee754,
            opcache: false,
        );
    }
}
