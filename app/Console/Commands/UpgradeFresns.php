<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace App\Console\Commands;

use App\Helpers\CacheHelper;
use App\Utilities\AppUtility;
use App\Utilities\CommandUtility;
use GuzzleHttp\Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;

class UpgradeFresns extends Command
{
    use Traits\UpgradeTrait;

    protected $signature = 'fresns:upgrade';

    protected $description = 'automatic upgrade fresns';

    protected $path = 'upgrade';

    protected $file;

    protected $extractPath;

    protected $newVersion;

    // replaced files, relative path => whether there is a backup (false: new file)
    protected $replacedFiles = [];

    protected $vendorHash;

    protected $isMigrating = false;

    const STEP_FAILURE = 0;
    const STEP_START = 1;
    const STEP_DOWNLOAD = 2;
    const STEP_EXTRACT = 3;
    const STEP_INSTALL = 4;
    const STEP_CLEAR = 5;
    const STEP_DONE = 6;

    // files that belong to the site, never overwritten once they exist
    const SITE_FILES = [
        '.env',
        'fresns.json',
        'public/.htaccess',
        'public/status.json',
    ];

    public function __construct()
    {
        parent::__construct();
    }

    // execute the console command
    public function handle()
    {
        Cache::forget('autoUpgradeTip');

        try {
            $this->updateStep(self::STEP_START);

            $newVersionInfo = AppUtility::newVersionInfo();

            if (empty($newVersionInfo['upgradePackage'])) {
                throw new \RuntimeException('Failed to get the new version information, please try again later.');
            }

            // Check if an upgrade is needed
            if (! AppUtility::checkVersion()) {
                $checkVersionTip = 'No new version, Already the latest version of Fresns.';

                $this->info($checkVersionTip);
                $this->info('Step --: Upgrade end');

                $this->cacheStep(self::STEP_DONE, $checkVersionTip);

                return Command::SUCCESS;
            }

            if (empty($newVersionInfo['upgradeAuto'])) {
                throw new \RuntimeException('This version does not support automatic upgrade, please upgrade manually.');
            }

            // AppHelper::VERSION is already loaded, it is still the old version after the files are replaced
            $this->newVersion = $newVersionInfo['version'];

            $this->download($newVersionInfo['upgradePackage'], $newVersionInfo['upgradePackageSha256'] ?? null);
            $this->extractFile();
            $this->upgradeCommand();
            $this->upgradeFinish();
            $this->clear();
        } catch (\Throwable $e) {
            return $this->upgradeFailure($e);
        }

        $this->updateStep(self::STEP_DONE);

        info('upgrade: done');

        return Command::SUCCESS;
    }

    // output update step info
    public function updateStep(int $step)
    {
        $stepInfo = match ($step) {
            self::STEP_FAILURE => 'Step --: Upgrade failure',
            self::STEP_START => 'Step 1/6: Initialization verification',
            self::STEP_DOWNLOAD => 'Step 2/6: Download upgrade package',
            self::STEP_EXTRACT => 'Step 3/6: Unzip the upgrade package',
            self::STEP_INSTALL => 'Step 4/6: Run the upgrade package to install the new version',
            self::STEP_CLEAR => 'Step 5/6: Clear cache',
            self::STEP_DONE => 'Step 6/6: Done',
            default => 'Step --: Upgrade end',
        };

        // upgrade step
        return $this->updateOutput($stepInfo, $step);
    }

    public function updateOutput($content, $step)
    {
        if ($step == self::STEP_FAILURE) {
            $this->error($content);
        } else {
            $this->info($content);
        }

        $this->cacheStep($step, $content);
    }

    // the step expires, so that a killed process does not block the next upgrade
    protected function cacheStep(int $step, string $tip): void
    {
        $expiresAt = now()->addMinutes(AppUtility::UPGRADE_STEP_MINUTES);

        Cache::put('autoUpgradeTip', $tip, $expiresAt);
        Cache::put('autoUpgradeStep', $step, $expiresAt);
    }

    // step 2: download upgrade pack(zip)
    public function download(string $downloadUrl, ?string $sha256 = null): bool
    {
        $this->updateStep(self::STEP_DOWNLOAD);
        info('upgrade: fresns download zip');

        $httpProxy = config('app.http_proxy');

        $options = [
            'proxy' => [
                'http' => $httpProxy,
                'https' => $httpProxy,
            ],
        ];
        $client = new Client($options);

        $filename = basename(parse_url($downloadUrl, PHP_URL_PATH));

        // remove the files left by the last upgrade
        $path = Storage::path($this->path);
        File::ensureDirectoryExists($path, 0775);
        File::cleanDirectory($path);

        $file = $path.'/'.$filename;

        $client->request('GET', $downloadUrl, [
            'sink' => $file,
        ]);

        if ($sha256 && ! hash_equals(strtolower($sha256), hash_file('sha256', $file))) {
            throw new \RuntimeException('The upgrade package is damaged or has been modified, the sha256 does not match.');
        }

        $this->file = $file;

        info('upgrade: fresns download done');

        return true;
    }

    // step 3: unzip the package and check the environment, no files of the site are changed yet
    public function extractFile(): bool
    {
        $this->updateStep(self::STEP_EXTRACT);
        info('upgrade: fresns unzip file');

        $this->extractPath = Storage::path($this->path.'/package');
        File::ensureDirectoryExists($this->extractPath, 0775);

        $zipFile = new \PhpZip\ZipFile();
        $zipFile->openFile($this->file)->extractTo($this->extractPath);
        $zipFile->close();

        if (! is_dir($this->extractPath.'/fresns')) {
            throw new \RuntimeException('The upgrade package is invalid.');
        }

        $this->checkRequirements($this->extractPath.'/fresns/composer.json');

        info('upgrade: fresns unzip done');

        return true;
    }

    // step 4-1: replace the files and execute the version command
    public function upgradeCommand(): bool
    {
        $this->updateStep(self::STEP_INSTALL);

        // a new process is needed for migrate to load the new files, prepared before the files are replaced
        $migrateProcess = CommandUtility::getPhpProcess([base_path('artisan'), 'migrate', '--force'])->setTimeout(null);

        $this->vendorHash = $this->getVendorHash();

        info('upgrade: fresns replace files');
        $this->replaceFiles();

        // the cached config and routes belong to the old version
        foreach (['config:clear', 'route:clear', 'event:clear'] as $command) {
            $this->callSilent($command);
        }

        info('upgrade: fresns upgrade command');

        // composer first, it is the most likely to fail and the database is not changed yet
        $this->backupFile('composer.lock');
        $this->composerUpdate();

        // composer may have taken a long time, renew the expiration time
        $this->cacheStep(self::STEP_INSTALL, (string) Cache::get('autoUpgradeTip'));

        // migrate command
        info('-- migrate command');
        $this->isMigrating = true;

        $migrateProcess->run(fn ($type, $line) => $this->output->write($line, false, OutputInterface::OUTPUT_RAW));

        $output = trim($migrateProcess->getOutput().$migrateProcess->getErrorOutput());
        info('-- -- migrate output: '.$output);

        if (! $migrateProcess->isSuccessful()) {
            // the reason follows the failed migration, then the stack trace
            $reason = preg_match('/[^\n]* FAIL\b.*/s', $output, $matches) ? $this->outputLines($matches[0], 5) : $this->outputLines($output, -10);

            throw new \RuntimeException("Failed to migrate the database.\n".$reason);
        }

        return true;
    }

    // step 4-2: edit fresns version info
    public function upgradeFinish(): bool
    {
        info('upgrade: fresns edit version');

        AppUtility::editVersion($this->newVersion);

        // the new version is installed, a later failure has nothing to restore
        $this->replacedFiles = [];

        return true;
    }

    // step 5: clear cache
    public function clear()
    {
        $this->updateStep(self::STEP_CLEAR);

        CacheHelper::clearAllCache();

        File::cleanDirectory(Storage::path($this->path));
    }

    // upgrade failure
    protected function upgradeFailure(\Throwable $e): int
    {
        logger()->error('upgrade: '.$e->getMessage(), ['exception' => $e]);

        $tip = $e->getMessage();

        if ($this->replacedFiles) {
            // the old files do not match the new packages or the new data
            if ($this->isMigrating || $this->getVendorHash() !== $this->vendorHash) {
                $tip .= "\nThe files of the new version are kept, please solve the problem and upgrade again.";
            } else {
                $tip .= "\n".$this->rollback();
            }
        }

        $this->error($tip);
        $this->error('Step --: Upgrade failure');
        $this->cacheStep(self::STEP_FAILURE, $tip);

        return Command::FAILURE;
    }

    // replace the files, everything is checked before the first file is changed
    protected function replaceFiles(): void
    {
        $sourcePath = $this->extractPath.'/fresns';

        $directories = [];
        $files = [];
        foreach (Finder::create()->in($sourcePath)->ignoreDotFiles(false)->ignoreVCS(false) as $item) {
            $relativePath = str_replace('\\', '/', $item->getRelativePathname());
            $target = base_path($relativePath);

            if ($item->isDir()) {
                $directories[] = $target;

                continue;
            }

            if (in_array($relativePath, self::SITE_FILES) && file_exists($target)) {
                continue;
            }

            // md5 is used to skip the same files
            if (is_file($target) && md5_file($item->getPathname()) === md5_file($target)) {
                continue;
            }

            $files[] = $relativePath;
        }

        $removedFiles = $this->getRemovedFiles();

        $unwritable = array_merge(
            array_filter($files, fn ($file) => ! $this->isReplaceable(base_path($file))),
            array_filter($removedFiles, fn ($file) => ! is_writable(dirname(base_path($file)))),
        );
        if ($unwritable) {
            throw new \RuntimeException('No permission to write '.count($unwritable).' files: '.implode(', ', array_slice($unwritable, 0, 5)));
        }

        foreach ($directories as $directory) {
            File::ensureDirectoryExists($directory);
        }

        foreach ($files as $file) {
            $this->backupFile($file);
            $this->copyFile($sourcePath.'/'.$file, base_path($file));
        }

        foreach ($removedFiles as $file) {
            $this->backupFile($file);
            unlink(base_path($file));
        }
    }

    // files deleted in the new version, listed in the removed.json file of the package (optional)
    protected function getRemovedFiles(): array
    {
        $removedJson = $this->extractPath.'/removed.json';
        if (! is_file($removedJson)) {
            return [];
        }

        $removedFiles = json_decode(file_get_contents($removedJson), true) ?? [];

        return array_values(array_filter($removedFiles, function ($file) {
            // the file is still in the new version, or it is not a file of the main program
            if (in_array($file, self::SITE_FILES) || in_array('..', explode('/', $file)) || is_file($this->extractPath.'/fresns/'.$file)) {
                return false;
            }

            return is_file(base_path($file));
        }));
    }

    // whether the file can be created or overwritten
    protected function isReplaceable(string $path): bool
    {
        if (file_exists($path)) {
            return is_writable($path);
        }

        do {
            $path = dirname($path);
        } while (! file_exists($path));

        return is_dir($path) && is_writable($path);
    }

    protected function backupFile(string $file): void
    {
        $source = base_path($file);
        $hasBackup = is_file($source);

        if ($hasBackup) {
            $this->copyFile($source, $this->getBackupPath($file));
        }

        $this->replacedFiles[$file] = $hasBackup;
    }

    protected function getBackupPath(string $file): string
    {
        return Storage::path($this->path.'/backup/'.$file);
    }

    protected function copyFile(string $source, string $target): void
    {
        File::ensureDirectoryExists(dirname($target));

        if (! copy($source, $target)) {
            throw new \RuntimeException('Failed to copy file: '.$target);
        }
    }

    // restore the replaced files
    protected function rollback(): string
    {
        info('upgrade: fresns restore files');

        try {
            foreach ($this->replacedFiles as $file => $hasBackup) {
                if ($hasBackup) {
                    $this->copyFile($this->getBackupPath($file), base_path($file));
                } else {
                    File::delete(base_path($file));
                }
            }
        } catch (\Throwable $e) {
            logger()->error('upgrade: restore files >> '.$e->getMessage(), ['exception' => $e]);

            return 'Failed to restore the files, please restore them manually from: '.$this->getBackupPath('');
        }

        return 'The files have been restored to the old version.';
    }

    // changed when composer has installed or updated any package
    protected function getVendorHash(): ?string
    {
        $installedJson = base_path('vendor/composer/installed.json');

        return is_file($installedJson) ? md5_file($installedJson) : null;
    }
}
