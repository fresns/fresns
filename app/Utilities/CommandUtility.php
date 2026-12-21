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

    public static function findBinary(string $name, array $extraDirs = []): ?string
    {
        $instance = static::make();

        // php: prefer the CLI binary of the running PHP (PHP_BINARY in cli, PHP_BINDIR/php in php-fpm)
        if ($name === 'php' && $php = (new PhpExecutableFinder())->find(false)) {
            return $php;
        }

        $extraDirs = array_merge($instance->defaultExtraDirs, $extraDirs);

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
            $path = trim((string) shell_exec("which {$name} 2>/dev/null"));

            if ($path) {
                return $path;
            }
        }

        // not verifiable (empty PATH in php-fpm, open_basedir or directory permission), use the conventional location
        return $defaultPath;
    }

    public static function getPhpProcess(array $argument): mixed
    {
        $instance = new static();

        $php = $instance->findBinary('php');

        if (empty($php)) {
            $phpPath = \PHP_BINDIR.'/php';

            throw new \RuntimeException("Please check php command parent directory permission, you can use command like: 'namei -l {$phpPath}'");
        }

        return $instance->createProcess([$php, ...$argument]);
    }

    public static function getComposerProcess(array $argument): mixed
    {
        $instance = new static();

        $composer = $instance->findBinary('composer');

        if (empty($composer) || ! file_exists($composer)) {
            $composer = '/usr/bin/composer';
        }

        if (Str::endsWith($composer, '.phar')) {
            $php = $instance->findBinary('php');

            return $instance->createProcess([$php, $composer, ...$argument]);
        }

        return $instance->createProcess([$composer, ...$argument]);
    }
}
