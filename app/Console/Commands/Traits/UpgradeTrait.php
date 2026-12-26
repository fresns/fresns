<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace App\Console\Commands\Traits;

use Fresns\PluginManager\Support\Process;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

trait UpgradeTrait
{
    // check the environment required by the new version
    protected function checkRequirements(string $composerJsonPath): void
    {
        $require = [];
        if (is_file($composerJsonPath)) {
            $require = json_decode(file_get_contents($composerJsonPath), true)['require'] ?? [];
        }

        foreach ($require as $name => $constraint) {
            // the lowest version in the constraint, for example: ^8.3 or ^8.3|^9.0
            if ($name == 'php' && preg_match_all('/\d+(?:\.\d+)*/', $constraint, $matches)) {
                $versions = $matches[0];
                usort($versions, 'version_compare');

                if (version_compare(PHP_VERSION, $versions[0], '<')) {
                    throw new \RuntimeException("The new version requires PHP {$constraint}, the current version is ".PHP_VERSION);
                }
            }

            if (str_starts_with($name, 'ext-') && ! extension_loaded(substr($name, 4))) {
                throw new \RuntimeException('The new version requires the PHP extension: '.substr($name, 4));
            }
        }

        $missingCommands = Process::missingCommands(['php', 'composer']);
        if ($missingCommands) {
            throw new \RuntimeException('Command not found: '.implode(', ', $missingCommands).'. Please set CLI_PATH in the .env file to the directory of the command');
        }
    }

    // composer update, the output is also written to the log because the panel discards it
    protected function composerUpdate(): void
    {
        info('-- composer command');

        $buffer = new class($this->output) extends BufferedOutput
        {
            public function __construct(private OutputInterface $console)
            {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                parent::doWrite($message, $newline);

                $this->console->write($message, $newline, OutputInterface::OUTPUT_RAW);
            }
        };

        try {
            $exitCode = $this->runCommand('plugin:composer-update', [], $buffer);
        } finally {
            $output = trim($buffer->fetch());

            info('-- -- composer output: '.$output);
        }

        if ($exitCode) {
            // the environment information is output before the composer update
            $output = Str::afterLast($output, '# Fresns Plugin Command');

            throw new \RuntimeException("Failed to update composer packages.\n".$this->outputLines($output, -10));
        }
    }

    // the first lines of the command output, a negative number for the last lines
    protected function outputLines(string $output, int $number): string
    {
        $output = preg_replace('/\e\[[\d;]*[A-Za-z]/', '', $output);

        $outputLines = array_filter(array_map('trim', preg_split('/\R/', $output)));

        return implode("\n", $number < 0 ? array_slice($outputLines, $number) : array_slice($outputLines, 0, $number));
    }
}
