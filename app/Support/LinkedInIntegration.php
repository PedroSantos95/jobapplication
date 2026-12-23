<?php

namespace App\Support;

use App\HelperTasks\HelperTaskQueue;
use App\Models\AppSetting;
use App\Models\AppSettingChange;
use App\Models\User;

/**
 * The one place that says whether anything related to LinkedIn may be used.
 * Task types ask it through LinkedInTask, routes through EnsureLinkedInIsOn
 * and screens through the shared `linkedInEnabled` prop.
 */
class LinkedInIntegration
{
    private const string SETTING = 'linkedin_enabled';

    public function __construct(private CurrentUser $currentUser, private HelperTaskQueue $queue) {}

    public function isOn(): bool
    {
        return AppSetting::isOn(self::SETTING);
    }

    public function turnOn(User $by): void
    {
        AppSetting::turn(self::SETTING, true, $by);
    }

    /**
     * Also cancels the queued tasks of everybody. A running one stops when
     * its helper next asks for anything.
     */
    public function turnOff(User $by): void
    {
        AppSetting::turn(self::SETTING, false, $by);

        foreach (User::query()->lazyById() as $user) {
            $this->currentUser->run($user, $this->queue->cancelNotAllowed(...));
        }
    }

    public function lastChange(): ?AppSettingChange
    {
        return AppSettingChange::query()
            ->with('author')
            ->where('key', self::SETTING)
            ->latest('id')
            ->first();
    }
}
