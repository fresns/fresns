<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace App\Fresns\Panel\Http\Controllers;

use App\Helpers\AppHelper;
use App\Helpers\CacheHelper;
use App\Models\App;
use App\Models\Config;
use App\Utilities\AppUtility;
use App\Utilities\CommandUtility;
use Illuminate\Support\Facades\Cache;

class UpgradeController extends Controller
{
    // view page
    public function show()
    {
        $currentVersion = AppUtility::currentVersion();
        $newVersionInfo = AppUtility::newVersionInfo();
        $checkVersion = AppUtility::checkVersion();
        $appVersion = AppHelper::VERSION;
        $versionCheckTime = Config::where('item_key', 'check_version_datetime')->first()?->item_value;

        $pluginsData = App::type(App::TYPE_PLUGIN)->where('is_upgrade', true)->get();
        $themesData = App::type(App::TYPE_THEME)->where('is_upgrade', true)->get();
        $appsData = App::whereIn('type', [App::TYPE_APP_REMOTE, App::TYPE_APP_DOWNLOAD])->where('is_upgrade', true)->get();
        $upgradeCount = App::where('is_upgrade', 1)->count();

        $autoUpgradeSteps = [
            1 => __('FsLang::tips.auto_upgrade_step_1'),
            2 => __('FsLang::tips.auto_upgrade_step_2'),
            3 => __('FsLang::tips.auto_upgrade_step_3'),
            4 => __('FsLang::tips.auto_upgrade_step_4'),
            5 => __('FsLang::tips.auto_upgrade_step_5'),
            6 => __('FsLang::tips.auto_upgrade_step_6'),
        ];

        $manualUpgradeSteps = [
            1 => __('FsLang::tips.manual_upgrade_step_1'),
            2 => __('FsLang::tips.manual_upgrade_step_2'),
            3 => __('FsLang::tips.manual_upgrade_step_3'),
            4 => __('FsLang::tips.manual_upgrade_step_4'),
            5 => __('FsLang::tips.manual_upgrade_step_5'),
            6 => __('FsLang::tips.manual_upgrade_step_6'),
            7 => __('FsLang::tips.manual_upgrade_step_7'),
        ];

        $autoUpgradeStepInt = AppUtility::upgradingStep('auto');
        $manualUpgradeStepInt = AppUtility::upgradingStep('manual');

        return view('FsView::dashboard.upgrade', compact(
            'currentVersion',
            'newVersionInfo',
            'checkVersion',
            'appVersion',
            'versionCheckTime',
            'pluginsData',
            'themesData',
            'appsData',
            'upgradeCount',
            'autoUpgradeSteps',
            'autoUpgradeStepInt',
            'manualUpgradeSteps',
            'manualUpgradeStepInt',
        ));
    }

    // check fresns and plugins version
    public function checkFresnsVersion()
    {
        CacheHelper::forgetFresnsKeys([
            'fresns_current_version',
            'fresns_new_version',
        ], 'fresnsSystems');

        $fresnsResp = \FresnsCmdWord::plugin('Fresns')->checkAppsVersions();

        if ($fresnsResp->isSuccessResponse()) {
            return $this->requestSuccess();
        }

        return back()->with('failure', $fresnsResp->getMessage());
    }

    // auto upgrade fresns
    public function autoUpgrade()
    {
        return $this->startUpgrade('auto', 'fresns:upgrade');
    }

    // manual upgrade fresns
    public function manualUpgrade()
    {
        return $this->startUpgrade('manual', 'fresns:manual-upgrade');
    }

    // run the upgrade command in the background
    protected function startUpgrade(string $type, string $command)
    {
        // passthru may be in disable_functions
        if (! function_exists('passthru')) {
            abort(403, 'passthru function is disabled');
        }

        if (! CommandUtility::getPhpProcess(['-v'])->run()->isSuccessful()) {
            abort(403, 'php command not found');
        }

        // two requests at the same time start only one upgrade
        $lock = Cache::lock('fresnsUpgradeStart', 10);
        if (! $lock->get()) {
            abort(403, __('FsLang::tips.upgrade_in_progress'));
        }

        try {
            // If the upgrade is already in progress, the upgrade button is not displayed
            if (AppUtility::upgradingStep($type)) {
                return $this->successResponse('upgrade');
            }

            // auto upgrade and manual upgrade cannot be run at the same time
            if (AppUtility::upgradingStep($type == 'auto' ? 'manual' : 'auto')) {
                abort(403, __('FsLang::tips.upgrade_in_progress'));
            }

            Cache::put("{$type}UpgradeStep", 1, now()->addMinutes(AppUtility::UPGRADE_STEP_MINUTES));

            passthru(escapeshellarg(CommandUtility::findBinary('php')).' '.escapeshellarg(base_path('artisan'))." {$command} > /dev/null &");
        } finally {
            $lock->release();
        }

        return $this->successResponse('upgrade');
    }

    // get upgrade step info
    public function upgradeInfo()
    {
        $autoUpgradeStep = Cache::get('autoUpgradeStep');
        $manualUpgradeStep = Cache::get('manualUpgradeStep');

        // redis returns a string, null: the step is not available when the cache is being cleared
        $upgradeInfo = [
            'autoUpgradeStep' => is_null($autoUpgradeStep) ? null : (int) $autoUpgradeStep,
            'autoUpgradeTip' => Cache::get('autoUpgradeTip') ?? '',
            'manualUpgradeStep' => is_null($manualUpgradeStep) ? null : (int) $manualUpgradeStep,
            'manualUpgradeTip' => Cache::get('manualUpgradeTip') ?? '',
        ];

        return response()->json($upgradeInfo);
    }
}
