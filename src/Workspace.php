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
 *   precompiled modules (wasmtime/), the modules Node.js runs (node/), the
 *   file cache of OPcache for the command line (opcache/, see
 *   {@see Console\OpcacheRestart}). Without a directory, Node.js and Wasmtime
 *   are not used;
 * - values (values(), value()): the versions of Wasmtime and Node.js, the
 *   source ids of the compilers, a failed download of Wasmtime. In the
 *   directory (values/), else in the cache. They hold what is true of this host
 *   (versions by binary path), so a directory keeps them next to it;
 * - modules compiled to PHP, as classes (loadClass(), storeClass()): in the
 *   directory, a directory per class (code/<class>/) with its file and the
 *   files it loads, loaded with `require` so OPcache caches them; else in the
 *   cache, all loaded with the class (with `eval`, which OPcache does not
 *   cache).
 *
 * The directory is created with mode 0700: a directory given when it is first
 * used, the default one when it is chosen.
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
     * @throws \LogicException when there is no directory
     */
    public function directory(string $name): string
    {
        if (null === $this->path) {
            throw new \LogicException('this workspace has no directory');
        }
        $directory = "{$this->path}/$name";
        if (!is_dir($directory)) {
            // and the workspace's directory, also with mode 0700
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
     * @throws \LogicException when there is no directory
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
     */
    public function loadClass(string $class): bool
    {
        if (null !== $this->path) {
            $file = $this->directory('code').'/'.self::name($class).'/'.self::shortName($class).'.php';
            if (!is_file($file)) {
                return false;
            }
            require_once $file;
        } else {
            $files = $this->values()->get(self::PREFIX.'code.'.self::name($class));
            if (!is_array($files)) {
                return false;
            }
            // the class first: the files it loads may extend it
            foreach ($files as $code) {
                if (!is_string($code) || !str_starts_with($code, '<?php')) {
                    return false;
                }
                eval(substr($code, 5));
            }
        }

        return class_exists($class, false);
    }

    /**
     * Keeps the code declaring a class (a complete `<?php` file), and the files
     * it loads, next to it. Files are written once, atomically (concurrent
     * requests see either no file or a complete one), the class's last, and
     * kept: the class names what they hold (PhpEngine names classes by the
     * module, the options and the compiler). Without a directory, all of them
     * load with the class.
     *
     * @param array<string, string> $files path (a file name) => contents
     *
     * @throws \RuntimeException when the code cannot be kept
     */
    public function storeClass(string $class, string $code, array $files = []): void
    {
        if (null === $this->path) {
            $this->values()->set(self::PREFIX.'code.'.self::name($class), [$code, ...array_values($files)]);

            return;
        }
        // the class's file last: once it is there, so are the files it loads
        foreach ([...$files, self::shortName($class).'.php' => $code] as $file => $contents) {
            $this->file('code/'.self::name($class).'/'.$file, static function (string $tmp) use ($contents): void {
                (new Filesystem())->dumpFile($tmp, $contents);
            });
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
     * A class name without its namespace.
     */
    private static function shortName(string $class): string
    {
        return substr((string) strrchr('\\'.$class, '\\'), 1);
    }
}
