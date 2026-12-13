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

use Psr\Log\LoggerInterface;
use UnWasm\Workspace;

/**
 * Restarts the command line with OPcache where PHP has it but leaves it off for
 * the CLI (opcache.enable_cli, off by default). Modules compiled to PHP are
 * large functions, which PHP runs several times faster once OPcache has
 * optimized them; the self-hosted compiler is one too. OPcache keeps what it
 * optimized in the workspace (opcache/, its file cache), so later runs skip
 * that work.
 *
 * The restarted process is the same PHP with the same ini files, and gets the
 * standard streams and arguments; its exit status is the command's. It does not
 * get options given with -d, and PHP run without ini files (-n) is not
 * restarted. UNWASM_NO_RESTART=1 turns the restart off; the restarted process
 * has it, so it does not restart again.
 */
final class OpcacheRestart
{
    public const ENV = 'UNWASM_NO_RESTART';

    /**
     * Restarts unless OPcache is on, cannot be, or the restart is off.
     *
     * @return ?int the exit status of the restarted process; null when not
     *              restarted
     */
    public static function run(Workspace $workspace, LoggerInterface $logger): ?int
    {
        $ini = php_ini_loaded_file();
        if (\PHP_SAPI !== 'cli' || !function_exists('proc_open') || '' !== (string) getenv(self::ENV)
            || !self::off() || (false === $ini && false === php_ini_scanned_files())) {
            return null;
        }
        /** @var list<string> $argv */
        $argv = $_SERVER['argv'];
        $options = self::options($workspace);
        $logger->info('unwasm: restarting PHP with OPcache on for the command line: {options}', ['options' => implode(' ', $options)]);
        $command = [\PHP_BINARY, ...(false === $ini ? [] : ['-c', $ini]), ...$options, ...$argv];
        $process = proc_open($command, [\STDIN, \STDOUT, \STDERR], $pipes, null, [self::ENV => '1'] + getenv());

        return false === $process ? null : proc_close($process);
    }

    /**
     * The ini options that turn OPcache on for the CLI, with its file cache in
     * the workspace when it has a directory; without, OPcache optimizes anew in
     * every process.
     *
     * @return list<string>
     */
    private static function options(Workspace $workspace): array
    {
        try {
            $cache = null === $workspace->path ? false : realpath($workspace->directory('opcache'));
        } catch (\RuntimeException) {
            $cache = false; // it cannot be made: the command reports it
        }

        return false === $cache ? ['-d', 'opcache.enable_cli=1']
            : ['-d', 'opcache.enable_cli=1', '-d', "opcache.file_cache=$cache", '-d', 'opcache.file_cache_only=1'];
    }

    /** Whether OPcache is loaded and enabled, but not for the CLI. */
    private static function off(): bool
    {
        return extension_loaded('Zend OPcache')
            && filter_var(ini_get('opcache.enable'), \FILTER_VALIDATE_BOOL)
            && !filter_var(ini_get('opcache.enable_cli'), \FILTER_VALIDATE_BOOL);
    }
}
