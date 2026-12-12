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

namespace UnWasm\Tests\Wast;

use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Exception\WasmException;
use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Extern\GlobalVar;
use UnWasm\Runtime\Linker;
use UnWasm\Runtime\SplitAbi;
use UnWasm\Runtime\Threads\Scheduler;
use UnWasm\Runtime\Threads\Thread;
use UnWasm\Wasi\Wasi;

/**
 * Executes a script plan: the PHP form of a .wast script, as produced by
 * `unwasm wast`. Collects passes, failures and skipped commands.
 *
 * Besides "spectest", a script can import "wasi_snapshot_preview1": one Wasi
 * per script (one process, so one instance links to it), without arguments,
 * environment or preopens, its standard streams in memory. Other host functions
 * come from host(). With $registerNamed, a named module instance is registered
 * under its name as well, as Wasmtime's script runner does.
 *
 * A `thread` command (the threads proposal) runs its commands in a thread of
 * the {@see Scheduler}, on a Runner of its own: its own registrations,
 * "spectest" and Wasi (no host() functions), and of the instances only the one
 * it shares. `wait`
 * joins it and adds its results, the failures marked with its name; threads
 * not waited for are joined when the script ends.
 */
final class Runner
{
    private Linker $linker;

    /** @var array<string, CompiledModule> */
    private array $named = [];

    /** @var array<string, class-string<CompiledModule>> module definitions by name ('' for the last one) */
    private array $definitions = [];

    private ?CompiledModule $current = null;

    /** @var array<string, array{Thread, self}> the threads not waited for, by name */
    private array $threads = [];

    public int $passed = 0;

    /** @var list<string> */
    public array $failures = [];

    /** @var list<string> */
    public array $skipped = [];

    public function __construct(
        private readonly bool $registerNamed = false,
    ) {
        $this->linker = new Linker();
        $this->linker->register('spectest', new SpectestHost());
        $this->linker->register(Wasi::MODULE, new Wasi(
            stdin: fopen('php://memory', 'r') ?: null,
            stdout: fopen('php://memory', 'w') ?: null,
            stderr: fopen('php://memory', 'w') ?: null,
        ));
    }

    /** Provides a host function to the script's modules. */
    public function host(string $module, string $name, FuncRef $function): void
    {
        $this->linker->define($module, $name, $function);
    }

    /** @param array<mixed> $plan */
    public function run(array $plan): void
    {
        foreach ($plan as $command) {
            if (!is_array($command)) {
                $this->failures[] = 'malformed plan entry: '.get_debug_type($command);
                continue;
            }
            try {
                $this->command($command);
            } catch (\Throwable $e) {
                $this->fail($command, sprintf('unexpected %s: %s', $e::class, $e->getMessage()));
            }
        }
        // (a join that fails ends every thread)
        while (null !== ($name = array_key_first($this->threads))) {
            try {
                $this->join($name);
            } catch (\Throwable $e) {
                $this->failures[] = sprintf('thread %s: unexpected %s: %s', $name, $e::class, $e->getMessage());
            }
        }
    }

    /** @param array<mixed> $c a plan command */
    private function command(array $c): void
    {
        switch ($c['type']) {
            case 'module':
                if (null !== $c['error']) {
                    $this->current = null;
                    $this->fail($c, 'module did not compile: '.Field::string($c['error']));

                    return;
                }
                $class = $this->define($c);
                $this->current = $this->linker->instantiate($class);
                $this->name($c['name'], $this->current);
                $this->pass();
                break;

            case 'module_definition':
                if (null !== $c['error']) {
                    $this->fail($c, 'module did not compile: '.Field::string($c['error']));

                    return;
                }
                $this->define($c);
                $this->pass();
                break;

            case 'module_instance':
                $definition = null === $c['module'] ? '' : Field::string($c['module']);
                $class = $this->definitions[$definition] ?? throw new \RuntimeException("no module definition named $definition");
                $this->current = $this->linker->instantiate($class);
                $this->name($c['name'], $this->current);
                $this->pass();
                break;

            case 'register':
                $this->linker->register(Field::string($c['as']), $this->instance($c['name']));
                break;

            case 'action':
                $this->perform(Field::list($c['action']));
                break;

            case 'thread':
                $child = new self($this->registerNamed);
                if (null !== $c['shared']) {
                    $child->name($c['shared'], $this->instance($c['shared']));
                }
                $commands = Field::list($c['commands']);
                $thread = Scheduler::spawn(static fn () => $child->run($commands));
                $this->threads[Field::string($c['name'])] = [$thread, $child];
                break;

            case 'wait':
                $this->join(Field::string($c['thread']));
                break;

            case 'assert_return':
                [$value, $types] = $this->perform(Field::list($c['action']));
                $expected = Field::list($c['expected']);
                // several results come back as an array
                $actual = match (strlen($types)) {
                    0 => [],
                    1 => [$value],
                    default => is_array($value) ? array_values($value) : [$value],
                };
                if (count($expected) !== count($actual)) {
                    $this->fail($c, sprintf('expected %d results, got %d', count($expected), count($actual)));
                    break;
                }
                foreach ($expected as $i => $pattern) {
                    if (!Values::matches(Field::list($pattern), $actual[$i], $types[$i])) {
                        $this->fail($c, sprintf('result %d: expected %s, got %s', $i, Values::describe(Field::list($pattern)), Values::show($actual[$i], $types[$i])));
                        break 2;
                    }
                }
                $this->pass();
                break;

            case 'assert_exception':
                try {
                    $this->perform(Field::list($c['action']));
                    $this->fail($c, 'expected an exception, but nothing was thrown');
                } catch (WasmException) {
                    $this->pass();
                }
                break;

            case 'assert_trap':
            case 'assert_exhaustion':
                $this->expectTrap($c, fn () => $this->perform(Field::list($c['action'])));
                break;

            case 'assert_trap_module':
                if (null !== $c['error']) {
                    $this->fail($c, 'module did not compile: '.Field::string($c['error']));
                    break;
                }
                $this->expectTrap($c, fn () => $this->linker->instantiate(Field::moduleClass($c['class'])));
                break;

            case 'assert_invalid':
            case 'assert_malformed':
                if (true === $c['rejected']) {
                    $this->pass();
                } else {
                    $this->fail($c, sprintf('module was not rejected (expected "%s")%s', Field::string($c['text']), null !== $c['error'] ? ': '.Field::string($c['error']) : ''));
                }
                break;

            case 'assert_custom':
                // custom sections do not affect execution: the module may be
                // rejected or not
                $this->pass();
                break;

            case 'assert_unlinkable':
                if (null !== $c['error']) {
                    $this->fail($c, 'module did not compile: '.Field::string($c['error']));
                    break;
                }
                try {
                    $this->linker->instantiate(Field::moduleClass($c['class']));
                    $this->fail($c, sprintf('module linked (expected "%s")', Field::string($c['text'])));
                } catch (LinkException) {
                    $this->pass();
                }
                break;

            default:
                $this->skipped[] = sprintf('line %d: %s', Field::int($c['line']), Field::string($c['what'] ?? $c['type']));
        }
    }

    /**
     * @param list<mixed> $action
     *
     * @return array{mixed, string} the result value (or null) and its type
     *                              character ('' for none)
     */
    private function perform(array $action): array
    {
        $instance = $this->instance($action[1]);
        $field = Field::string($action[2]);

        if ('get' === $action[0]) {
            $global = $instance->export($field);
            if (!$global instanceof GlobalVar) {
                throw new \RuntimeException("no exported global '$field'");
            }

            return [$global->value, $global->type];
        }

        $ref = $instance->export($field);
        if (!$ref instanceof FuncRef) {
            throw new \RuntimeException("no exported function '$field'");
        }
        $args = array_map(fn ($arg) => Values::argument(Field::list($arg)), Field::list($action[3]));
        $result = CompiledModule::call($ref, $args);
        [, $resultType] = SplitAbi::signature($ref->type);

        return [$result, $resultType];
    }

    /**
     * Waits for a thread to finish and adds its results.
     *
     * @throws Trap when every thread waits without a timeout: the threads end
     */
    private function join(string $name): void
    {
        [$thread, $child] = $this->threads[$name] ?? throw new \RuntimeException("no thread named $name");
        try {
            Scheduler::join($thread);
        } catch (\Throwable $e) {
            // every thread has ended: what they did is all there is
            foreach ($this->threads as $other => [, $runner]) {
                $this->merge($other, $runner);
            }
            $this->threads = [];

            throw $e;
        }
        unset($this->threads[$name]);
        $this->merge($name, $child);
    }

    private function merge(string $name, self $child): void
    {
        $this->passed += $child->passed;
        foreach ($child->failures as $failure) {
            $this->failures[] = "thread $name: $failure";
        }
        foreach ($child->skipped as $skipped) {
            $this->skipped[] = "thread $name: $skipped";
        }
    }

    /**
     * Records the class of a compiled module under its name and as the last
     * definition.
     *
     * @param array<mixed> $c a module command
     *
     * @return class-string<CompiledModule>
     */
    private function define(array $c): string
    {
        $class = Field::moduleClass($c['class']);
        $this->definitions[''] = $class;
        if (null !== $c['name']) {
            $this->definitions[Field::string($c['name'])] = $class;
        }

        return $class;
    }

    /** Names an instance, when the command gives a name. */
    private function name(mixed $name, CompiledModule $instance): void
    {
        if (null === $name) {
            return;
        }
        $this->named[Field::string($name)] = $instance;
        if ($this->registerNamed) {
            $this->linker->register(Field::string($name), $instance);
        }
    }

    private function instance(mixed $name): CompiledModule
    {
        $instance = null === $name ? $this->current : ($this->named[Field::string($name)] ?? null);

        return $instance ?? throw new \RuntimeException('no module instance'.(null !== $name ? ' named '.Field::string($name) : ''));
    }

    /** @param array<mixed> $c */
    private function expectTrap(array $c, \Closure $fn): void
    {
        $text = Field::string($c['text']);
        try {
            $fn();
            $this->fail($c, "expected trap \"$text\", but nothing was thrown");
        } catch (Trap $trap) {
            if (str_contains($trap->getMessage(), $text) || str_contains($text, $trap->getMessage())) {
                $this->pass();
            } else {
                $this->fail($c, sprintf('expected trap "%s", got "%s"', $text, $trap->getMessage()));
            }
        }
    }

    private function pass(): void
    {
        ++$this->passed;
    }

    /** @param array<mixed> $c */
    private function fail(array $c, string $message): void
    {
        $this->failures[] = sprintf('line %d (%s): %s', Field::int($c['line'] ?? 0), Field::string($c['type'] ?? '?'), $message);
    }
}
