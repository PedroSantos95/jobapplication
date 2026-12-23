<?php

namespace App\HelperTasks;

use App\Enums\LinkedInUse;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;

/**
 * Deletes the LinkedIn session from the person's computer.
 */
class LinkedInDisconnect extends LinkedInTask
{
    public function name(): string
    {
        return 'linkedin_disconnect';
    }

    public function countsAs(): ?LinkedInUse
    {
        return null;
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        LinkedInAccount::current()->checked(null);
    }
}
