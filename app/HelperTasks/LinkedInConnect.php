<?php

namespace App\HelperTasks;

use App\Enums\LinkedInUse;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;

/**
 * Opens LinkedIn on the person's computer and says whether they are signed
 * in. If not, they sign in themselves in that window.
 */
class LinkedInConnect extends LinkedInTask
{
    public function name(): string
    {
        return 'linkedin_connect';
    }

    public function countsAs(): ?LinkedInUse
    {
        return null;
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        LinkedInAccount::current()->checked($result['connected'] === true ? $task->helper_id : null);
    }
}
