<?php

namespace App\HelperTasks;

use App\Support\LinkedInIntegration;

/**
 * Base for every task type that has anything to do with LinkedIn, so none
 * exists while the integration is off.
 */
abstract class LinkedInTask extends HelperTaskType
{
    final public function isAllowed(): bool
    {
        return app(LinkedInIntegration::class)->isOn();
    }
}
