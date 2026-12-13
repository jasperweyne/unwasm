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

namespace UnWasm\Engine\Wasmtime;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use UnWasm\Compiler\CompileException;
use UnWasm\Engine\Command;
use UnWasm\Workspace;

/**
 * The Wasmtime command line (https://wasmtime.dev), which runs command modules,
 * instances and the wasm builds of the compiler natively.
 *
 * find() takes a Wasmtime that is already there; install() also downloads a
 * release from GitHub. The workspace holds the releases and the modules
 * precompiled for them (by binary and its version) in wasmtime/.
 *
 * The version (`wasmtime --version`) is asked once, and kept in the values of
 * the workspace, by the binary's path. The version alone does not tell builds
 * apart (the i686 and x86_64 releases print the same one, but compile to other
 * code), so the path is part of the key too. A binary replaced at its path
 * makes the kept version stale: Wasmtime then refuses the modules precompiled
 * for the old one, until the value goes (clear the values of the workspace
 * after an upgrade).
 */
final class Wasmtime
{
    private const RELEASES = 'https://api.github.com/repos/bytecodealliance/wasmtime/releases';

    private ?string $version = null;

    /**
     * @param LoggerInterface $logger told before a module is precompiled
     *
     * @throws \InvalidArgumentException for a workspace without a directory
     */
    public function __construct(
        public readonly string $path,
        public readonly Workspace $workspace,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        if (null === $workspace->path) {
            throw new \InvalidArgumentException('Wasmtime needs a workspace with a directory');
        }
    }

    /**
     * The binary named by $UNWASM_WASMTIME, else a release installed in the
     * workspace ($version, or the newest), else `wasmtime` on the PATH; null
     * when there is none, processes cannot be started or the workspace has no
     * directory. Never downloads.
     */
    public static function find(Workspace $workspace = new Workspace(), ?string $version = null, LoggerInterface $logger = new NullLogger()): ?self
    {
        if (null === $workspace->path || !function_exists('proc_open')) {
            return null;
        }
        $candidates = [
            getenv('UNWASM_WASMTIME') ?: null,
            self::installed($workspace, $version),
            null === $version ? (new ExecutableFinder())->find('wasmtime') : null,
        ];
        foreach ($candidates as $path) {
            if (null !== $path && is_file($path) && is_executable($path)) {
                return new self($path, $workspace, $logger);
            }
        }

        return null;
    }

    /**
     * find(), else downloads a release for this host into the workspace: the
     * latest stable one (see {@see self::build()}), or $version (e.g. "50.0.3"),
     * with the PSR-18 client and PSR-17 request factory. The download must
     * match the SHA-256 digest GitHub publishes for it (releases since mid-2025
     * have one); it is unpacked with `tar` (Windows' bsdtar unpacks the .zip
     * builds too).
     *
     * @throws DownloadException when the release cannot be downloaded
     * @throws \RuntimeException when the workspace has no directory, processes
     *                           cannot be started, Wasmtime has no build for
     *                           this host, or the download cannot be verified
     */
    public static function install(
        ClientInterface $client,
        RequestFactoryInterface $requests,
        Workspace $workspace = new Workspace(),
        ?string $version = null,
        LoggerInterface $logger = new NullLogger(),
    ): self {
        $version = null !== $version ? ltrim($version, 'v') : null;
        $found = self::find($workspace, $version, $logger);
        if (null !== $found) {
            return $found;
        }
        if (null === $workspace->path || !function_exists('proc_open')) {
            throw new \RuntimeException('Wasmtime needs a workspace with a directory, and proc_open()');
        }
        $platform = self::hostPlatform() ?? throw new \RuntimeException(sprintf('Wasmtime has no build for %s %s', \PHP_OS_FAMILY, php_uname('m')));
        $url = self::RELEASES.(null === $version ? '?per_page=100' : "/tags/v$version");
        try {
            $releases = json_decode(self::fetch($url, $client, $requests), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new DownloadException("unexpected response from $url: {$e->getMessage()}", 0, $e);
        }
        [$version, $name, $url, $digest] = self::build(null === $version ? (array) $releases : [$releases], $platform)
            ?? throw new \RuntimeException(sprintf('no %s with a build for %s and its digest (releases before mid-2025 have none)', null !== $version ? "Wasmtime $version" : 'stable Wasmtime release', $platform));
        $logger->info('unwasm: downloading Wasmtime {version} ({url})', ['version' => $version, 'url' => $url]);
        $bytes = self::fetch($url, $client, $requests);
        if (!hash_equals($digest, hash('sha256', $bytes))) {
            throw new \RuntimeException("$name does not match its SHA-256 digest");
        }

        $releases = $workspace->directory('wasmtime');
        $release = "wasmtime-v$version-$platform";
        $filesystem = new Filesystem();
        $work = $releases.'/.install-'.bin2hex(random_bytes(6));
        try {
            $filesystem->dumpFile("$work/$name", $bytes);
            $tar = new Process(['tar', '-xf', "$work/$name", '-C', $work], timeout: null);
            if (0 !== $tar->run()) {
                throw new \RuntimeException("cannot unpack $name with tar: ".trim($tar->getErrorOutput()));
            }
            // a concurrent install may have finished first
            if (!is_dir("$releases/$release")) {
                $filesystem->rename("$work/$release", "$releases/$release");
            }
        } finally {
            $filesystem->remove($work);
        }

        return self::find($workspace, $version, $logger) ?? throw new \RuntimeException("no Wasmtime binary in $releases/$release");
    }

    /**
     * The platform part of release build names ("x86_64-linux", ...) for an
     * \PHP_OS_FAMILY value and a php_uname('m') value; null for platforms
     * Wasmtime does not build for.
     */
    public static function platform(string $os, string $machine, bool $musl = false): ?string
    {
        $arch = match (strtolower($machine)) {
            'x86_64', 'amd64', 'x64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            'i386', 'i486', 'i586', 'i686', 'x86' => 'i686',
            'armv7', 'armv7l', 'armv8l' => 'armv7',
            'riscv64' => 'riscv64gc',
            's390x' => 's390x',
            default => null,
        };
        $system = match ($os) {
            'Linux' => $musl ? 'musl' : 'linux',
            'Darwin' => 'macos',
            'Windows' => 'windows',
            default => null,
        };
        $supported = [
            'linux' => ['x86_64', 'aarch64', 'i686', 'armv7', 'riscv64gc', 's390x'],
            'musl' => ['x86_64', 'aarch64'],
            'macos' => ['x86_64', 'aarch64'],
            'windows' => ['x86_64', 'aarch64', 'i686'],
        ];

        return null !== $arch && null !== $system && in_array($arch, $supported[$system], true) ? "$arch-$system" : null;
    }

    /**
     * The platform of this host (see {@see self::platform()}). 32-bit PHP on a
     * 64-bit kernel means a 32-bit userland, which needs the 32-bit build.
     */
    public static function hostPlatform(): ?string
    {
        $machine = php_uname('m');
        if (\PHP_INT_SIZE === 4) {
            $machine = match (strtolower($machine)) {
                'x86_64', 'amd64', 'x64' => 'i686',
                'aarch64', 'arm64' => 'armv7',
                default => $machine,
            };
        }

        return self::platform(\PHP_OS_FAMILY, $machine, \PHP_OS_FAMILY === 'Linux' && (glob('/lib/ld-musl-*') ?: []) !== []);
    }

    /**
     * The highest stable release in a GitHub releases listing that has a build
     * for a platform, with its published SHA-256: its version, the build's name
     * and download URL, and the digest. Not GitHub's "latest", which can be a
     * patch release of an older line.
     *
     * @internal
     *
     * @param array<mixed> $releases
     *
     * @return ?array{string, string, string, string}
     */
    public static function build(array $releases, string $platform): ?array
    {
        $best = null;
        foreach ($releases as $release) {
            $tag = is_array($release) && ($release['draft'] ?? null) === false && ($release['prerelease'] ?? null) === false ? $release['tag_name'] ?? null : null;
            if (!is_string($tag) || 1 !== preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $m) || (null !== $best && version_compare($m[1], $best[0], '<='))) {
                continue;
            }
            $name = sprintf('wasmtime-v%s-%s.%s', $m[1], $platform, str_ends_with($platform, '-windows') ? 'zip' : 'tar.xz');
            foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
                $digest = is_array($asset) && ($asset['name'] ?? null) === $name ? $asset['digest'] ?? null : null;
                if (is_string($digest) && str_starts_with($digest, 'sha256:') && is_string($asset['browser_download_url'] ?? null)) {
                    $best = [$m[1], $name, $asset['browser_download_url'], strtolower(substr($digest, 7))];
                }
            }
        }

        return $best;
    }

    /**
     * The `wasmtime run` options and module arguments that give a module the
     * command line, environment and preopened directories of a command.
     *
     * @return array{list<string>, list<string>}
     */
    public static function wasi(Command $command): array
    {
        $args = $command->args;
        $options = ['--argv0', (string) array_shift($args)];
        foreach ($command->env as $name => $value) {
            $options[] = '--env';
            $options[] = "$name=$value";
        }
        foreach ($command->preopens as $guest => $host) {
            $options[] = '--dir';
            $options[] = "$host::$guest";
        }

        return [$options, $args];
    }

    /**
     * A process running a module (see {@see self::command()}).
     *
     * @param list<string> $options
     * @param list<string> $args
     *
     * @throws CompileException when Wasmtime cannot compile the module
     */
    public function run(string $wasm, array $options = [], array $args = []): Process
    {
        return new Process($this->command($wasm, $options, $args), timeout: null);
    }

    /**
     * The command line running a module (precompiled), with `wasmtime run`
     * options before it and the module's arguments after it. Preloaded modules
     * (precompiled too) are instantiated first, for the module to import from
     * by their name. Shared memories (the threads proposal) are allowed, as in
     * the other engines.
     *
     * @param list<string>          $options
     * @param list<string>          $args
     * @param array<string, string> $preload name => module
     *
     * @return list<string>
     *
     * @throws CompileException when Wasmtime cannot compile a module
     */
    public function command(string $wasm, array $options = [], array $args = [], array $preload = []): array
    {
        foreach ($preload as $name => $module) {
            array_push($options, '--preload', "$name=".$this->precompile($module));
        }

        return [$this->path, 'run', '-C', 'cache=n', '-W', 'shared-memory=y', '--allow-precompiled', ...$options, $this->precompile($wasm), ...$args];
    }

    /**
     * A module (binary or text) compiled to native code for this Wasmtime
     * binary and version: the path of the .cwasm file, cached by content.
     */
    private function precompile(string $wasm): string
    {
        $file = sprintf('wasmtime/precompiled/%s/%s.cwasm', substr(hash('xxh128', "{$this->path}\0{$this->version()}"), 0, 16), hash('xxh128', $wasm));

        return $this->workspace->file($file, function (string $tmp) use ($wasm): void {
            $this->logger->info('unwasm: precompiling a module ({bytes} bytes of wasm) with Wasmtime, kept in the workspace', ['bytes' => strlen($wasm)]);
            $filesystem = new Filesystem();
            try {
                $filesystem->dumpFile("$tmp.wasm", $wasm);
                // Wasmtime's own cache is off (here and in run()): this one
                // replaces it, and it needs a writable home directory
                $process = new Process([$this->path, 'compile', '-C', 'cache=n', '-o', $tmp, "$tmp.wasm"], timeout: null);
                if (0 !== $process->run()) {
                    throw new CompileException(trim($process->getErrorOutput()));
                }
            } finally {
                $filesystem->remove("$tmp.wasm");
            }
        });
    }

    /**
     * What `wasmtime --version` prints, e.g. "wasmtime 51.0.1 (af889753a
     * 2026-12-04)": asked once and kept (in the values of the workspace).
     *
     * @throws \RuntimeException when the binary does not run
     */
    private function version(): string
    {
        return $this->version ??= $this->workspace->value('wasmtime.version.'.hash('xxh128', $this->path), function (): string {
            $process = new Process([$this->path, '--version']);
            if (0 !== $process->run()) {
                throw new \RuntimeException("cannot run {$this->path}: ".trim($process->getErrorOutput()));
            }

            return trim($process->getOutput());
        });
    }

    /**
     * The binary of a release installed in the workspace ($version, or the
     * newest); null when there is none.
     */
    private static function installed(Workspace $workspace, ?string $version): ?string
    {
        $platform = self::hostPlatform();
        $releases = "{$workspace->path}/wasmtime";
        if (null === $platform || !is_dir($releases)) {
            return null;
        }
        $exe = \PHP_OS_FAMILY === 'Windows' ? 'wasmtime.exe' : 'wasmtime';
        $best = null;
        foreach (glob("$releases/wasmtime-v*-$platform/$exe") ?: [] as $binary) {
            $release = basename(dirname($binary));
            $v = substr($release, strlen('wasmtime-v'), -strlen("-$platform"));
            if ((null === $version || $v === $version) && (null === $best || version_compare($v, $best[0], '>'))) {
                $best = [$v, $binary];
            }
        }

        return $best[1] ?? null;
    }

    /**
     * @throws DownloadException
     */
    private static function fetch(string $url, ClientInterface $client, RequestFactoryInterface $requests): string
    {
        try {
            // GitHub redirects release downloads; PSR-18 clients need not follow
            $redirects = 0;
            do {
                $response = $client->sendRequest($requests->createRequest('GET', $url)->withHeader('User-Agent', 'unwasm'));
                $location = $response->getHeaderLine('Location');
                $status = $response->getStatusCode();
                $redirect = $status >= 300 && $status < 400 && '' !== $location && $redirects++ < 5;
                if ($redirect) {
                    $url = $location;
                }
            } while ($redirect);
            if (200 !== $response->getStatusCode()) {
                throw new DownloadException("cannot download $url: HTTP {$response->getStatusCode()}");
            }

            return (string) $response->getBody();
        } catch (ClientExceptionInterface $e) {
            throw new DownloadException("cannot download $url: {$e->getMessage()}", 0, $e);
        }
    }
}
