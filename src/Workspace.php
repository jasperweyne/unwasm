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

namespace UnWasm;

use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What UnWasm keeps between runs, in a directory or, without one, in a PSR-16
 * cache. Of three kinds:
 *
 * - files, in the directory (directory(), file()): Wasmtime's releases and
 *   precompiled modules (wasmtime/), the modules Node.js runs (node/). Without
 *   a directory, Node.js and Wasmtime are not used;
 * - values (values(), value()): the versions of Wasmtime and Node.js, the
 *   source ids of the compilers, a failed download of Wasmtime. In the
 *   directory (values/), else in the cache. They hold what is true of this host
 *   (versions by binary path), so a directory keeps them next to it;
 * - modules compiled to PHP, as classes (loadClass(), storeClass()): files in
 *   the directory (code/), loaded with `require` so OPcache caches them; else
 *   in the cache (loaded with `eval`, which OPcache does not cache).
 *
 * Code runs from the directory, so it must be private to this user: it is
 * created with mode 0700, and one that another user owns or others can write to
 * is refused. A directory given is created when it is first used; the default
 * one when it is chosen.
 *
 *     new Workspace();                    // unwasm-<uid> in the system's temporary directory, else var/work-<uid>, else memory
 *     new Workspace('/var/cache/unwasm');
 *     new Workspace($apcu);               // no directory: PHP only, compiled modules in APCu
 *     Workspace::memory();                // nothing kept: every process compiles anew
 */
final class Workspace
{
    private const PREFIX = 'unwasm.';

    /**
     * The directory; null when there is none (a cache was given, or no default
     * could be).
     */
    public readonly ?string $path;

    private ?CacheInterface $values;

    private bool $checked = false;

    /**
     * @param string|CacheInterface|null $storage a directory; a cache, for no
     *                                            directory; default: see
     *                                            {@see self::defaultPath()},
     *                                            else memory
     */
    public function __construct(string|CacheInterface|null $storage = null)
    {
        $storage ??= self::defaultPath() ?? new Psr16Cache(new ArrayAdapter());
        $this->path = is_string($storage) ? $storage : null;
        $this->values = $storage instanceof CacheInterface ? $storage : null;
    }

    /** A workspace that keeps everything in memory, for the process. */
    public static function memory(): self
    {
        return new self(new Psr16Cache(new ArrayAdapter()));
    }

    /**
     * The first that can be written (or created): "unwasm-<uid>" in the
     * system's temporary directory, else "var/work-<uid>" in this package, for
     * shared hosting, whose open_basedir often leaves out the temporary
     * directory but not the code's; else null. Not the package first: deploys
     * may keep vendor/ read-only, or replace it.
     */
    private static function defaultPath(): ?string
    {
        $user = function_exists('posix_geteuid') ? (string) posix_geteuid() : (getenv('USERNAME') ?: 'user');
        foreach ([sys_get_temp_dir()."/unwasm-$user", dirname(__DIR__)."/var/work-$user"] as $path) {
            // silenced: paths outside open_basedir warn, as does a mkdir()
            // that another process wins (is_dir() again)
            if ((@is_dir($path) || @mkdir($path, 0o700, true) || @is_dir($path)) && @is_writable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * A directory in the workspace's directory, created if needed: its path.
     *
     * @throws \LogicException   when there is no directory
     * @throws \RuntimeException when the directory is not private to this user
     */
    public function directory(string $name): string
    {
        $this->check();
        $directory = "{$this->path}/$name";
        if (!is_dir($directory)) {
            (new Filesystem())->mkdir($directory, 0o700);
        }

        return $directory;
    }

    /**
     * A file in the directory that is made once and kept (by content, as its
     * name says): $make writes it to the temporary path it is given, which is
     * then renamed into place, so a concurrent reader never sees a part of it.
     *
     * @param string                 $file its path in the directory
     * @param \Closure(string): void $make
     *
     * @throws \LogicException   when there is no directory
     * @throws \RuntimeException when the directory is not private to this user
     */
    public function file(string $file, \Closure $make): string
    {
        $path = $this->directory(dirname($file)).'/'.basename($file);
        if (is_file($path)) {
            return $path;
        }
        $filesystem = new Filesystem();
        $tmp = "$path.".bin2hex(random_bytes(6));
        try {
            $make($tmp);
            $filesystem->rename($tmp, $path, true);
        } finally {
            $filesystem->remove($tmp);
        }

        return $path;
    }

    /**
     * The values (PSR-16; UnWasm's keys start with "unwasm."): the given cache,
     * else one in the directory, made on first use.
     *
     * @throws \RuntimeException when the directory is not private to this user
     */
    public function values(): CacheInterface
    {
        return $this->values ??= new Psr16Cache(new FilesystemAdapter(directory: $this->directory('values')));
    }

    /**
     * A value ("unwasm.$key"), made once and kept.
     *
     * @param \Closure(): string $make
     */
    public function value(string $key, \Closure $make): string
    {
        $value = $this->values()->get(self::PREFIX.$key);
        if (!is_string($value)) {
            $value = $make();
            $this->values()->set(self::PREFIX.$key, $value);
        }

        return $value;
    }

    /**
     * Declares a class compiled before (see {@see self::storeClass()}); false
     * when it is not kept.
     *
     * @throws \RuntimeException when the directory is not private to this user
     */
    public function loadClass(string $class): bool
    {
        if (null !== $this->path) {
            $file = $this->directory('code').'/'.self::name($class).'.php';
            if (!is_file($file)) {
                return false;
            }
            require_once $file;
        } else {
            $code = $this->values()->get(self::PREFIX.'code.'.self::name($class));
            if (!is_string($code) || !str_starts_with($code, '<?php')) {
                return false;
            }
            eval(substr($code, 5));
        }

        return class_exists($class, false);
    }

    /**
     * Keeps the code declaring a class (a complete `<?php` file). A file is
     * written once, atomically (concurrent requests see either no file or a
     * complete one), and kept: its name, the class, says what it holds
     * (PhpEngine names classes by the module, the options and the compiler).
     *
     * @throws \RuntimeException when the directory is not private to this user,
     *                           or the code cannot be kept
     */
    public function storeClass(string $class, string $code): void
    {
        if (null !== $this->path) {
            $this->file('code/'.self::name($class).'.php', static function (string $tmp) use ($code): void {
                (new Filesystem())->dumpFile($tmp, $code);
            });
        } else {
            $this->values()->set(self::PREFIX.'code.'.self::name($class), $code);
        }
    }

    /**
     * A class name as a file name or PSR-16 key (which may not hold {}()/\@:).
     */
    private static function name(string $class): string
    {
        return str_replace('\\', '.', ltrim($class, '\\'));
    }

    /**
     * Creates the directory with mode 0700, or checks that it is private to
     * this user (once).
     *
     * @throws \LogicException   when there is no directory
     * @throws \RuntimeException for another owner or wider permissions
     */
    private function check(): void
    {
        if ($this->checked) {
            return;
        }
        if (null === $this->path) {
            throw new \LogicException('this workspace has no directory');
        }
        if (!is_dir($this->path)) {
            (new Filesystem())->mkdir($this->path, 0o700);
        }
        if (\PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, $this->path);
            $perms = fileperms($this->path);
            $owner = fileowner($this->path);
            if (false === $perms || ($perms & 0o077) !== 0
                || (function_exists('posix_geteuid') && $owner !== posix_geteuid())) {
                throw new \RuntimeException("{$this->path} must be owned by this user and private to it (mode 0700)");
            }
        }
        $this->checked = true;
    }
}
