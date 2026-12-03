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

namespace UnWasm\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use UnWasm\Compiler\CompileOptions;
use UnWasm\Compiler\Precision;
use UnWasm\Runtime\Target;

/**
 * The compiler's code options on the command line: of `compile`, and of `run`
 * for when it compiles a module to PHP.
 */
final class CompileOptionsInput
{
    private const FAST = ['i32', 'i64', 'f32', 'all'];

    /** Adds the options; $label starts their descriptions. */
    public static function configure(Command $command, string $label = ''): void
    {
        $command
            ->addOption('target', null, InputOption::VALUE_REQUIRED, $label.'PHP integer model: int64 needs 64-bit PHP, int32 runs on any PHP (default: int64 on 64-bit PHP, else int32)')
            ->addOption('dispatch-depth', null, InputOption::VALUE_REQUIRED, $label.'lower block chains nested deeper than N to dispatch regions (default 512; 0 lowers every targeted block)')
            ->addOption('indent', null, InputOption::VALUE_NONE, $label.'indent the generated code PER-CS style (default: no indentation, which keeps deeply nested code small)')
            ->addOption('fast', null, InputOption::VALUE_REQUIRED, $label.'trade exactness for speed: i32, i64, f32 (comma-separated) or all (default: exact)')
            ->addOption('no-bounds-checks', null, InputOption::VALUE_NONE, $label.'leave out memory bounds checks (unsafe: an out of bounds access is undefined)');
    }

    /** @throws \InvalidArgumentException for an invalid value */
    public static function read(InputInterface $input): CompileOptions
    {
        $target = $input->getOption('target');
        $depth = $input->getOption('dispatch-depth') ?? '512';
        $fast = $input->getOption('fast');
        assert((null === $target || is_string($target)) && is_string($depth) && (null === $fast || is_string($fast)));
        if (!ctype_digit($depth)) {
            throw new \InvalidArgumentException("--dispatch-depth takes a number, not '$depth'");
        }
        $fast = null === $fast ? [] : explode(',', $fast);
        foreach (array_diff($fast, self::FAST) as $category) {
            throw new \InvalidArgumentException("unknown --fast category '$category': i32, i64, f32 or all");
        }
        $all = in_array('all', $fast, true);

        return new CompileOptions(
            null === $target ? null : Target::tryFrom($target) ?? throw new \InvalidArgumentException("unknown target '$target': int64 or int32"),
            (int) $depth,
            (bool) $input->getOption('indent'),
            new Precision(
                $all || in_array('i32', $fast, true),
                $all || in_array('i64', $fast, true),
                $all || in_array('f32', $fast, true),
                true !== $input->getOption('no-bounds-checks'),
            ),
        );
    }
}
