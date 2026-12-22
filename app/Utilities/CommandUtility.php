<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace App\Utilities;

use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

class CommandUtility
{
    protected $executableFinder;

    protected $defaultExtraDirs = [
        '/usr/bin/',
        '/usr/local/bin/',
    ];

    public function __construct()
    {
        $this->executableFinder = new ExecutableFinder();

        if (function_exists('base_path')) {
            $this->defaultExtraDirs = array_merge($this->defaultExtraDirs, [base_path()]);
        }
    }

    public static function make(): static
    {
        return new static();
    }

    public static function getRealpath($path): static|bool
    {
        return realpath($path);
    }

    public static function formatCommand($command): mixed
    {
        if (is_string($command)) {
            $command = explode(' ', $command);
        }

        return $command;
    }

    public function createProcess(array $command, ?string $cwd = null, ?array $env = null, $input = null, ?float $timeout = 60): mixed
    {
        return tap(new Process(...func_get_args()));
    }

    // split a PATH string into directories
    protected static function splitPath(?string $path): array
    {
        return array_filter(array_map(fn ($dir) => rtrim(trim($dir), '/'), explode(PATH_SEPARATOR, (string) $path)));
    }

    // Build the PATH used to find php and composer, same rule as Fresns\PluginManager\Support\Process::getPath()
    public static function getPath(): string
    {
        // php-fpm clears the environment by default, the shell then falls back to its built-in PATH
        $path = getenv('PATH');
        if (! $path && function_exists('shell_exec')) {
            $path = trim((string) shell_exec('echo "$PATH"'));
        }

        $currentDirs = static::splitPath($path);

        // the running PHP, only when it is not in PATH, so that the existing order is kept
        $phpDirs = array_diff(array_filter([PHP_BINARY ? dirname(PHP_BINARY) : null, PHP_BINDIR]), $currentDirs);

        $commonDirs = [
            '/usr/local/bin',
            '/usr/bin',
            '/bin',
            '/opt/homebrew/bin', // Homebrew (Apple silicon)
            '/opt/cpanel/composer/bin', // cPanel
        ];

        return implode(PATH_SEPARATOR, array_unique(array_merge(static::splitPath(config('app.cli_path')), $phpDirs, $currentDirs, $commonDirs)));
    }

    public static function findBinary(string $name, array $extraDirs = []): ?string
    {
        $instance = static::make();

        // CLI_PATH in the .env file takes precedence
        foreach (static::splitPath(config('app.cli_path')) as $dir) {
            if (@is_file("{$dir}/{$name}") && @is_executable("{$dir}/{$name}")) {
                return "{$dir}/{$name}";
            }
        }

        // php: prefer the CLI binary of the running PHP (PHP_BINARY in cli, PHP_BINDIR/php in php-fpm)
        if ($name === 'php' && $php = (new PhpExecutableFinder())->find(false)) {
            return $php;
        }

        $extraDirs = array_merge(static::splitPath(static::getPath()), $instance->defaultExtraDirs, $extraDirs);

        $extraDirs = array_map(fn ($dir) => rtrim($dir, '/'), $extraDirs);

        $path = $instance->executableFinder->find($name, null, $extraDirs);

        if ($path) {
            return $path;
        }

        $defaultPath = match ($name) {
            'php' => \PHP_BINDIR.'/php',
            'composer' => '/usr/bin/composer',
            default => null,
        };

        if (is_null($defaultPath)) {
            return null;
        }

        $disableFunctions = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        if (function_exists('shell_exec') && ! in_array('shell_exec', $disableFunctions)) {
            // shell_exec returns null or false when nothing is found
            $path = trim((string) shell_exec('export PATH='.escapeshellarg(static::getPath()).'; command -v '.escapeshellarg($name).' 2>/dev/null'));

            if ($path) {
                return $path;
            }
        }

        // not verifiable (shell_exec is disabled or directory permission), use the conventional location
        return $defaultPath;
    }

    public static function getPhpProcess(array $argument): mixed
    {
        $instance = new static();

        $php = $instance->findBinary('php');
        $env = ['PATH' => static::getPath()];

        if (empty($php)) {
            $phpPath = \PHP_BINDIR.'/php';

            throw new \RuntimeException("Please check php command parent directory permission, you can use command like: 'namei -l {$phpPath}'");
        }

        return $instance->createProcess([$php, ...$argument], null, $env);
    }

    public static function getComposerProcess(array $argument): mixed
    {
        $instance = new static();

        $composer = $instance->findBinary('composer');
        $env = ['PATH' => static::getPath()]; // the composer script itself looks up php in PATH

        if (Str::endsWith($composer, '.phar')) {
            $php = $instance->findBinary('php');

            return $instance->createProcess([$php, $composer, ...$argument], null, $env);
        }

        return $instance->createProcess([$composer, ...$argument], null, $env);
    }
}
