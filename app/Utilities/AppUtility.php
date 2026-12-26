<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace App\Utilities;

use App\Helpers\AppHelper;
use App\Helpers\CacheHelper;
use App\Helpers\ConfigHelper;
use App\Helpers\StrHelper;
use App\Models\Account;
use App\Models\App as AppModel;
use App\Models\Config;
use App\Models\UserRole;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class AppUtility
{
    const BASE_URL = 'https://app.fresns.org';
    const WEBSITE_URL = 'https://fresns.org';
    const COMMUNITY_URL = 'https://discuss.fresns.org';
    const APP_CENTER_URL = 'https://apps.fresns.org';
    // Locales the App Center serves under a URL prefix (en is its default and has no prefix)
    const APP_CENTER_LOCALES = ['es', 'fr', 'de', 'it', 'ja', 'ko', 'ru', 'pt', 'id', 'hi', 'zh-hans', 'zh-hant'];
    const WEBSITE_URL_ARR = [
        'en' => 'https://fresns.org',
        'zh-Hans' => 'https://fresns.org/zh-hans',
    ];
    // Expiration time of the upgrade step cache, longer than the composer update timeout (15 minutes)
    const UPGRADE_STEP_MINUTES = 30;

    public static function currentVersion(): ?string
    {
        $cacheKey = 'fresns_current_version';
        $cacheTag = 'fresnsSystems';
        $fresnsJson = CacheHelper::get($cacheKey, $cacheTag);

        if (empty($fresnsJson)) {
            $fresnsFile = file_get_contents(
                base_path('fresns.json')
            );

            $fresnsJson = json_decode($fresnsFile, true);

            CacheHelper::put($fresnsJson, $cacheKey, $cacheTag, now()->addDays(), 1);
        }

        return $fresnsJson['version'] ?? '';
    }

    // get the json of app.fresns.org, empty when the host is unreachable
    protected static function getFresnsJson(string $path): array
    {
        try {
            $response = Http::fresns()->connectTimeout(5)->timeout(15)->get($path);

            return $response->ok() ? ($response->json() ?? []) : [];
        } catch (\Throwable $e) {
            info("fresns http: {$path} >> ".$e->getMessage());

            return [];
        }
    }

    public static function newVersionInfo(): array
    {
        $cacheKey = 'fresns_new_version';
        $cacheTag = 'fresnsSystems';

        $newVersionInfo = CacheHelper::get($cacheKey, $cacheTag);

        if (empty($newVersionInfo)) {
            $newVersionInfo = AppUtility::getFresnsJson('/v3/version-5.json');

            CacheHelper::put($newVersionInfo, $cacheKey, $cacheTag, now()->addHours(6), 10);
        }

        $newVersionArr = [
            'version' => AppHelper::VERSION,
            'releaseDate' => null,
            'changeIntro' => 'https://fresns.org/intro/changelog.html',
            'upgradeAuto' => false,
            'upgradeIntro' => 'https://fresns.org/intro/changelog.html',
            'upgradePackage' => null,
        ];

        if ($newVersionInfo) {
            $buildType = ConfigHelper::fresnsConfigByItemKey('build_type');

            $newVersionArr = $buildType == 1 ? $newVersionInfo['stableBuild'] : $newVersionInfo['betaBuild'];
        }

        return $newVersionArr;
    }

    public static function fresnsNews(): ?array
    {
        $cacheKey = 'fresns_news';
        $cacheTag = 'fresnsSystems';

        $news = CacheHelper::get($cacheKey, $cacheTag);

        if (empty($news)) {
            $news = AppUtility::getFresnsJson('/v3/news.json');

            CacheHelper::put($news, $cacheKey, $cacheTag, now()->addHours(3), 5);
        }

        $newsList = [
            [
                'date' => '03/28/2024',
                'title' => '[Must Read] Help/Questions',
                'link' => 'https://fresns.org/guide/faq.html',
                'color' => '#f40',
            ],
            [
                'date' => '03/28/2024',
                'title' => '[Must Read] Guide to give feedback to Fresns official questions',
                'link' => 'https://fresns.org/guide/feedback.html',
                'color' => '#f40',
            ],
            [
                'date' => '03/28/2024',
                'title' => 'Introduction of 16 excellent features of Fresns product',
                'link' => 'https://fresns.org/intro/features.html',
                'color' => null,
            ],
            [
                'date' => '03/28/2024',
                'title' => 'The design concept of Fresns social networking service software',
                'link' => 'https://docs.fresns.org/extensions/guide/idea.html',
                'color' => null,
            ],
        ];

        if ($news) {
            $newsList = StrHelper::languageContent($news, App::getLocale());
        }

        return $newsList;
    }

    public static function writeEnvironment(array $dbConfig, ?string $appUrl = null): void
    {
        // Get the config file template
        $envExamplePath = app_path('Fresns/Install/Config/.env.template');
        $envPath = base_path('.env');

        $envTemp = file_get_contents($envExamplePath);

        $appKey = Encrypter::generateKey(config('app.cipher'));
        $appKey = sprintf('base64:%s', base64_encode($appKey));

        if (empty($appUrl)) {
            $appUrl = str_replace(\request()->getRequestUri(), '', \request()->getUri());
        }

        $driver = $dbConfig['DB_CONNECTION'];

        // Temp write key
        $template = [
            'APP_KEY' => $appKey,
            'APP_URL' => $appUrl,
            'APP_TIMEZONE' => $dbConfig['DB_TIMEZONE'],
            'DB_CONNECTION' => $driver,
            'DB_HOST' => ($driver == 'sqlite') ? '' : $dbConfig['DB_HOST'],
            'DB_PORT' => ($driver == 'sqlite') ? '' : $dbConfig['DB_PORT'],
            'DB_DATABASE' => $dbConfig['DB_DATABASE'],
            'DB_USERNAME' => ($driver == 'sqlite') ? '' : $dbConfig['DB_USERNAME'],
            'DB_PASSWORD' => ($driver == 'sqlite') ? '' : $dbConfig['DB_PASSWORD'],
        ];

        foreach ($template as $key => $value) {
            $envTemp = str_replace('{'.$key.'}', $value, $envTemp);
        }

        // Write config
        file_put_contents($envPath, $envTemp);
    }

    public static function writeInstallTime(): void
    {
        Config::updateOrCreate([
            'item_key' => 'installed_datetime',
        ], [
            'item_value' => now(),
            'item_type' => 'string',
        ]);

        // install.lock
        $installLock = base_path('install.lock');

        file_put_contents($installLock, now()->toDateTimeString());
    }

    public static function isInstalled(): bool
    {
        if (file_exists(base_path('install.lock'))) {
            return true;
        }

        try {
            $installedDatetime = Config::where('item_key', 'installed_datetime')->value('item_value');
            if (! empty($installedDatetime)) {
                return true;
            }

            return Account::query()->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function makeAdminAccount(string $email, string $password): void
    {
        $fresnsResp = \FresnsCmdWord::plugin('Fresns')->createAccount([
            'type' => Account::CREATE_TYPE_EMAIL,
            'account' => $email,
            'password' => $password,
            'createUser' => true,
            'userInfo' => [
                'nickname' => 'Admin',
                'username' => 'admin',
            ],
        ]);

        $aid = $fresnsResp->getData('aid');

        // set account to admin
        Account::where('aid', $aid)->update([
            'type' => Account::TYPE_SYSTEM_ADMIN,
        ]);

        UserRole::where('user_id', 1)->where('is_main', 1)->update([
            'role_id' => 1,
        ]);
    }

    public static function checkVersion(): bool
    {
        $currentVersion = AppUtility::currentVersion();
        $newVersion = AppUtility::newVersionInfo()['version'];

        if (version_compare($currentVersion, $newVersion) == -1) {
            return true; // There is a new version
        }

        return false; // No new version
    }

    // the step of the upgrade in progress, null when it is not started or has ended
    public static function upgradingStep(string $type): ?int
    {
        [$cacheKey, $doneStep] = match ($type) {
            'auto' => ['autoUpgradeStep', 6],
            'manual' => ['manualUpgradeStep', 7],
        };

        $step = (int) Cache::get($cacheKey);

        return ($step > 0 && $step < $doneStep) ? $step : null;
    }

    public static function editVersion(string $version): bool
    {
        $fresnsJsonPath = base_path('fresns.json');
        $statusJsonPath = public_path('status.json');

        // fresns.json
        try {
            $fresnsJsonContents = file_get_contents($fresnsJsonPath);
            $fresnsJson = json_decode($fresnsJsonContents, true);
        } catch (\Exception $e) {
            $fresnsJson = [
                'name' => 'Fresns',
                'version' => $version,
                'license' => 'Apache-2.0',
                'homepage' => 'https://fresns.org',
                'plugins' => [],
            ];
        }

        // status.json
        try {
            $statusJsonContents = file_get_contents($statusJsonPath);
            $statusJson = json_decode($statusJsonContents, true);
        } catch (\Exception $e) {
            $statusJson = [
                'name' => 'Fresns',
                'version' => $version,
                'activate' => true,
                'deactivateDescribe' => [
                    'default' => '',
                ],
            ];
        }

        $fresnsJson['version'] = $version;
        $statusJson['version'] = $version;

        $editFresnsContent = json_encode($fresnsJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK);
        file_put_contents($fresnsJsonPath, $editFresnsContent);

        $editStatusContent = json_encode($statusJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK);
        file_put_contents($statusJsonPath, $editStatusContent);

        return true;
    }

    public static function checkPluginsStatus(): void
    {
        $fresnsJsonFile = file_get_contents(config('plugins.manager.default.file'));

        $fresnsJson = json_decode($fresnsJsonFile, true);

        $plugins = $fresnsJson['plugins'] ?? null;

        $pluginModels = AppModel::type(AppModel::TYPE_PLUGIN)->get();

        foreach ($pluginModels as $plugin) {
            $status = $plugins[$plugin->fskey] ?? false;

            $plugin->is_enabled = $status;
            $plugin->save();
        }
    }

    public static function getMarketHeaders(): array
    {
        // config keys
        $configKeys = [
            'installed_datetime',
            'build_type',
            'site_url',
            'site_name',
            'site_desc',
            'site_copyright_name',
            'language_status',
            'language_menus',
            'default_language',
        ];

        $configs = Config::whereIn('item_key', $configKeys)->get();

        $installedDatetime = $configs->where('item_key', 'installed_datetime')->first()?->item_value;
        $buildType = $configs->where('item_key', 'build_type')->first()?->item_value;

        $siteUrl = $configs->where('item_key', 'site_url')->first()?->item_value;

        $siteName = $configs->where('item_key', 'site_name')->first()?->item_value;
        $siteNameStringify = $siteName ? base64_encode(json_encode($siteName)) : null;

        $siteDesc = $configs->where('item_key', 'site_desc')->first()?->item_value;
        $siteDescStringify = $siteDesc ? base64_encode(json_encode($siteDesc)) : null;

        $siteCopyrightName = $configs->where('item_key', 'site_copyright_name')->first()?->item_value;
        $siteCopyrightNameStringify = $siteCopyrightName ? base64_encode($siteCopyrightName) : null;

        $languageStatus = $configs->where('item_key', 'language_status')->first()?->item_value;
        $defaultLanguage = $configs->where('item_key', 'default_language')->first()?->item_value;

        $languageMenus = $configs->where('item_key', 'language_menus')->first()?->item_value;
        $languageMenusStringify = $languageMenus ? base64_encode(json_encode($languageMenus)) : null;

        return [
            'X-Fresns-Panel-Locale' => App::getLocale(),
            'X-Fresns-Installed-Datetime' => $installedDatetime,
            'X-Fresns-Build-Type' => $buildType,
            'X-Fresns-Version' => AppHelper::VERSION,
            'X-Fresns-Database' => config('database.default'),
            'X-Fresns-Http-Host' => request()->getHost(),
            'X-Fresns-Http-Port' => request()->getPort(),
            'X-Fresns-System-Url' => config('app.url'),
            'X-Fresns-Site-Url' => $siteUrl,
            'X-Fresns-Site-Name' => $siteNameStringify,
            'X-Fresns-Site-Desc' => $siteDescStringify,
            'X-Fresns-Site-Copyright-Name' => $siteCopyrightNameStringify,
            'X-Fresns-Site-Timezone' => config('app.timezone'),
            'X-Fresns-Site-Language-Status' => $languageStatus ? 1 : 0,
            'X-Fresns-Site-Language-Menus' => $languageMenusStringify,
            'X-Fresns-Site-Language-Default' => $defaultLanguage,
        ];
    }
}
