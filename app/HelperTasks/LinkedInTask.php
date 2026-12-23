<?php

namespace App\HelperTasks;

use App\Enums\HelperCapability;
use App\Enums\LinkedInUse;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Support\LinkedInIntegration;
use App\Support\LinkedInLimits;

/**
 * Base for every task type that has anything to do with LinkedIn, so none
 * exists while the integration is off and all of them share the limits.
 */
abstract class LinkedInTask extends HelperTaskType
{
    /**
     * The daily limit it counts towards. Null is only for what the person
     * does themselves in the browser window: it is not counted, and also runs
     * while LinkedIn is paused.
     */
    abstract public function countsAs(): ?LinkedInUse;

    /**
     * Whether each attempt counts towards the limit. If not, the type calls
     * LinkedInLimits::countNow() itself. It still starts only while there is
     * room for one more.
     */
    public function countsWhenStarted(): bool
    {
        return true;
    }

    public function capability(): HelperCapability
    {
        return HelperCapability::Browser;
    }

    final public function isAllowed(): bool
    {
        return app(LinkedInIntegration::class)->isOn();
    }

    final public function canStart(Helper $helper): bool
    {
        return app(LinkedInLimits::class)->canStart($this, $helper);
    }

    final public function start(HelperTask $task, Helper $helper): bool
    {
        return app(LinkedInLimits::class)->start($this, $task, $helper);
    }
}
