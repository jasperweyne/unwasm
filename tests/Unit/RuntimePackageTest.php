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

namespace UnWasm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * lib/ is the runtime package (jasperweyne/unwasm-runtime): compiled modules
 * need only it. It may use its own namespaces, PHP's built-in classes and
 * functions, and the packages its composer.json requires; nothing of src/. The
 * main package autoloads lib/ too and replaces the runtime package, so the two
 * are released together, at one version.
 *
 * TODO: publish it: Packagist takes one package per repository, so each release
 * needs a read-only split of lib/ (as Symfony does with splitsh).
 */
#[CoversNothing]
final class RuntimePackageTest extends TestCase
{
    private const LIB = __DIR__.'/../../lib';

    public function testUsesOnlyItselfPhpAndWhatItRequires(): void
    {
        $allowed = self::prefixes(self::LIB.'/composer.json');
        foreach (self::requiredPackages() as $package) {
            $allowed = [...$allowed, ...self::prefixes(dirname(__DIR__, 2)."/vendor/$package/composer.json")];
        }

        $foreign = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::LIB, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            foreach (self::names((string) file_get_contents($file->getPathname())) as $name) {
                if (!self::isAllowed($name, $allowed)) {
                    $foreign[] = substr($file->getPathname(), strlen(self::LIB) + 1).": $name";
                }
            }
        }

        self::assertSame([], array_values(array_unique($foreign)));
    }

    public function testRequiresOnlyPsrInterfaces(): void
    {
        foreach (self::requiredPackages() as $package) {
            self::assertStringStartsWith('psr/', $package, 'the runtime package stays free of implementations');
        }
    }

    /**
     * The namespaced names a file refers to absolutely: fully qualified ones,
     * and imports (a relative name stays in the file's own namespace).
     *
     * @return list<string>
     */
    private static function names(string $code): array
    {
        $names = [];
        $tokens = array_values(\PhpToken::tokenize($code));
        $depth = 0;
        foreach ($tokens as $i => $token) {
            $depth += match ($token->text) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
            if ($token->is(\T_NAME_FULLY_QUALIFIED)) {
                $names[] = ltrim($token->text, '\\');
            } elseif ($token->is(\T_NAME_QUALIFIED) && 0 === $depth && self::follows($tokens, $i, \T_USE)) {
                // an import (in a class body, `use` takes a trait)
                $names[] = $token->text;
            }
        }

        // names in the global namespace are PHP's (\PHP_INT_SIZE, \strlen)
        return array_values(array_filter($names, static fn (string $name): bool => str_contains($name, '\\')));
    }

    /** @param list<\PhpToken> $tokens */
    private static function follows(array $tokens, int $i, int $id): bool
    {
        for ($j = $i - 1; $j >= 0; --$j) {
            if (!$tokens[$j]->isIgnorable()) {
                return $tokens[$j]->is($id);
            }
        }

        return false;
    }

    /** @param list<string> $allowed */
    private static function isAllowed(string $name, array $allowed): bool
    {
        foreach ($allowed as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }
        // PHP's own (Random\Randomizer, ...)
        foreach ([$name, substr($name, 0, (int) strrpos($name, '\\'))] as $candidate) {
            if ((class_exists($candidate) || interface_exists($candidate) || enum_exists($candidate)) && (new \ReflectionClass($candidate))->isInternal()) {
                return true;
            }
            if (function_exists($candidate) && (new \ReflectionFunction($candidate))->isInternal()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the packages lib/composer.json requires */
    private static function requiredPackages(): array
    {
        $json = json_decode((string) file_get_contents(self::LIB.'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $require = $json['require'] ?? [];
        self::assertIsArray($require);

        return array_values(array_filter(array_map('strval', array_keys($require)), static fn (string $name): bool => str_contains($name, '/')));
    }

    /** @return list<string> the PSR-4 prefixes of a package */
    private static function prefixes(string $composerJson): array
    {
        $json = json_decode((string) file_get_contents($composerJson), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $autoload = $json['autoload'] ?? [];
        self::assertIsArray($autoload);
        $psr4 = $autoload['psr-4'] ?? [];
        self::assertIsArray($psr4);

        return array_map('strval', array_keys($psr4));
    }
}
