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

namespace UnWasm\Wasi;

use Psr\Clock\ClockInterface;
use Random\Randomizer;
use UnWasm\Runtime\CompiledModule;
use UnWasm\Runtime\Exception\LinkException;
use UnWasm\Runtime\Exception\Trap;
use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Extern\Memory;
use UnWasm\Runtime\HostModule;
use UnWasm\Runtime\Instance;
use UnWasm\Runtime\Threads\Scheduler;
use UnWasm\Wasi\Calls\EnvironmentCalls;
use UnWasm\Wasi\Calls\FdCalls;
use UnWasm\Wasi\Calls\PathCalls;
use UnWasm\Wasi\Calls\PollCalls;
use UnWasm\Wasi\Calls\SockCalls;
use UnWasm\Wasi\Calls\Syscall;
use UnWasm\Wasi\Fd\Descriptors;
use UnWasm\Wasi\Fd\DirectoryDescriptor;
use UnWasm\Wasi\Fd\Filetype;
use UnWasm\Wasi\Fd\Rights;
use UnWasm\Wasi\Fd\StreamDescriptor;

/**
 * WASI preview1 (`wasi_snapshot_preview1`) in PHP: a host module, registered in
 * a Linker like any instance. PhpEngine runs command modules with it; use it
 * directly where PHP also works with the instance:
 *
 *     $wasi = new Wasi(args: ['app', '--help'], preopens: ['/' => $dir]);
 *     $linker = new Linker();
 *     $linker->register(Wasi::MODULE, $wasi);
 *     $exitCode = $wasi->start($linker->instantiate($class));
 *
 * One Wasi is one process: the functions work on the exported memory of the
 * instance that imports them, which the linker hands over (see
 * {@see self::linked()}). Files are PHP stream resources (not PSR-7 streams,
 * which would make the runtime depend on more than psr/clock); preopened
 * directories are sandboxes (see {@see DirectoryDescriptor}). As preview1 has
 * it, a guest cannot open sockets: it accepts connections on listening sockets
 * the host gives it (see SockCalls). Works on 32-bit PHP.
 *
 * The functions are the `#[Syscall]` methods of EnvironmentCalls, FdCalls,
 * PathCalls, PollCalls and SockCalls, which share the descriptor table.
 */
final class Wasi implements HostModule
{
    /** The module name WASI preview1 modules import from. */
    public const MODULE = 'wasi_snapshot_preview1';

    /** @var list<class-string<EnvironmentCalls|FdCalls|PathCalls|PollCalls|SockCalls>> */
    private const GROUPS = [EnvironmentCalls::class, FdCalls::class, PathCalls::class, PollCalls::class, SockCalls::class];

    /** @var array<string, FuncRef> import name => function */
    private array $functions = [];

    /** The memory the functions work on, once linked. */
    private ?Memory $memory = null;

    /** @var array<class-string, EnvironmentCalls|FdCalls|PathCalls|PollCalls|SockCalls> the function groups, on that memory */
    private array $groups = [];

    private readonly Descriptors $fds;

    private readonly ClockInterface $clock;

    private readonly Randomizer $random;

    private readonly Limits $limits;

    /**
     * @param list<string>          $args      the command line, program name
     *                                         first
     * @param array<string, string> $env       environment variables
     * @param array<string, string> $preopens  guest path => host directory
     * @param resource|null         $stdin     default: none (descriptor 0 is
     *                                         closed)
     * @param resource|null         $stdout    default: none (descriptor 1 is
     *                                         closed)
     * @param resource|null         $stderr    default: none (descriptor 2 is
     *                                         closed)
     * @param ?ClockInterface       $clock     the realtime clock (PSR-20),
     *                                         default: the system clock
     * @param ?Randomizer           $random    for `random_get`, default: a
     *                                         secure one
     * @param ?Limits               $limits    what the guest may use, default:
     *                                         Limits' defaults
     * @param list<mixed>           $listeners listening stream sockets
     *                                         (stream_socket_server(); a
     *                                         \Socket with the sockets
     *                                         extension), after the preopens
     */
    public function __construct(
        private readonly array $args = [],
        private readonly array $env = [],
        array $preopens = [],
        mixed $stdin = null,
        mixed $stdout = null,
        mixed $stderr = null,
        ?ClockInterface $clock = null,
        ?Randomizer $random = null,
        ?Limits $limits = null,
        array $listeners = [],
    ) {
        $this->limits = $limits ?? new Limits();
        $this->fds = new Descriptors($this->limits->descriptors);
        $stdio = [[$stdin, Rights::FD_READ], [$stdout, Rights::FD_WRITE], [$stderr, Rights::FD_WRITE]];
        foreach ($stdio as $fd => [$stream, $rights]) {
            if (null === $stream) {
                continue;
            }
            if (!is_resource($stream)) {
                throw new \InvalidArgumentException("standard stream $fd is not a stream resource");
            }
            $this->fds->add(new StreamDescriptor($stream, null, '', Filetype::CHARACTER_DEVICE, $rights | Rights::STDIO, 0), $fd);
        }
        foreach ($preopens as $guest => $host) {
            $real = realpath($host);
            if (false === $real || !is_dir($real)) {
                throw new \InvalidArgumentException("preopened directory '$host' does not exist");
            }
            // from 3, where programs look for them, whichever standard streams there are
            // @phpstan-ignore cast.useless (PHP keeps a numeric-string key as an int)
            $this->fds->add(new DirectoryDescriptor($real, '', (string) $guest, Rights::DIRECTORY, Rights::ALL), 3);
        }
        foreach ($listeners as $i => $listener) {
            // (a \Socket exists only with the sockets extension)
            $listener = $listener instanceof \Socket ? socket_export_stream($listener) : $listener;
            $type = is_resource($listener) ? stream_get_meta_data($listener)['stream_type'] : '';
            if (!str_starts_with($type, 'tcp_socket') && 'unix_socket' !== $type) {
                throw new \InvalidArgumentException("listener $i is not a stream socket");
            }
            // unbuffered, so fd_read, sock_recv and peeking see the same bytes
            stream_set_read_buffer($listener, 0);
            $this->fds->add(new StreamDescriptor($listener, null, '', Filetype::SOCKET_STREAM, Rights::LISTENER, Rights::SOCKET, 0), 3);
        }
        $this->clock = $clock ?? new SystemClock();
        $this->random = $random ?? new Randomizer();

        foreach (self::GROUPS as $group) {
            foreach ((new \ReflectionClass($group))->getMethods() as $method) {
                foreach ($method->getAttributes(Syscall::class) as $attribute) {
                    $syscall = $attribute->newInstance();
                    $name = $method->name;
                    // WASI's i32 parameters are all unsigned (pointers, sizes,
                    // fds, flags), so they are taken as such here. On 32-bit
                    // PHP one past 2^31 stays negative: an out of bounds
                    // pointer.
                    $u32 = \PHP_INT_SIZE === 8 ? array_keys(str_split(explode(':', $syscall->type)[0]), 'i', true) : [];
                    $fn = function (mixed ...$args) use ($group, $name, $u32): mixed {
                        $args = array_values($args);
                        foreach ($u32 as $i) {
                            if (is_int($args[$i])) {
                                $args[$i] &= 0xFFFFFFFF;
                            }
                        }

                        return $this->group($group)->$name(...$args);
                    };
                    // functions returning an errno (all but proc_exit)
                    if (str_ends_with($syscall->type, ':i')) {
                        $fn = static fn (mixed ...$args): int => self::call($fn, array_values($args), $syscall->faults);
                    }
                    $this->functions[$syscall->name] = FuncRef::host($syscall->type, $fn);
                }
            }
        }
    }

    public function export(string $name): ?FuncRef
    {
        return $this->functions[$name] ?? null;
    }

    /**
     * Takes the memory the importing instance exports as "memory", as WASI
     * requires. A second instance with another memory is refused: it would be
     * another process.
     */
    public function linked(Instance $importer): void
    {
        $memory = $importer->export('memory');
        if (!$memory instanceof Memory) {
            throw new LinkException('a WASI module must export its memory as "memory"');
        }
        if (null !== $this->memory && $this->memory !== $memory) {
            throw new LinkException('this Wasi is linked to another instance already: use one Wasi per instance');
        }
        $this->memory = $memory;
        $this->groups = [
            EnvironmentCalls::class => new EnvironmentCalls($memory, $this->args, $this->env, $this->clock, $this->random),
            FdCalls::class => new FdCalls($memory, $this->fds, $this->limits->fileSize),
            PathCalls::class => new PathCalls($memory, $this->fds),
            PollCalls::class => new PollCalls($memory, $this->fds),
            SockCalls::class => new SockCalls($memory, $this->fds),
        ];
    }

    /**
     * Runs a command module (its `_start` export) and returns the exit code.
     * Its threads (see {@see WasiThreads}) end with it, as a process's do.
     */
    public function start(CompiledModule $instance): int
    {
        try {
            $instance->invoke('_start');
        } catch (ProcExit $exit) {
            return $exit->exitCode;
        } finally {
            Scheduler::reset();
        }

        return 0;
    }

    /**
     * A function group, on the linked memory.
     *
     * @param class-string $group
     */
    private function group(string $group): EnvironmentCalls|FdCalls|PathCalls|PollCalls|SockCalls
    {
        return $this->groups[$group]
            ?? throw new \LogicException('WASI is not linked to an instance: register it in the Linker that instantiates the module');
    }

    /**
     * Runs a WASI function: a WasiError becomes its errno, an out of bounds
     * memory access EFAULT (when it $faults, see {@see Syscall::$faults}).
     *
     * @param list<mixed> $args
     */
    private static function call(\Closure $fn, array $args, bool $faults): int
    {
        try {
            $fn(...$args);

            return Errno::SUCCESS->value;
        } catch (WasiError $e) {
            return $e->errno->value;
        } catch (Trap $e) {
            return $faults ? Errno::FAULT->value : throw $e;
        }
    }
}
