<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UserOwnedModel;
use Illuminate\Auth\Access\Response;

class JobPostingPolicy extends UserOwnedPolicy
{
    /** Everybody reads a shared job. Only its feed changes it. */
    public function view(User $user, UserOwnedModel $record): Response
    {
        return $record->isShared() ? Response::allow() : parent::view($user, $record);
    }

    /** Only changes what this person sees. */
    public function archive(User $user, UserOwnedModel $record): Response
    {
        return $this->view($user, $record);
    }

    /** Only changes what this person sees. */
    public function separate(User $user, UserOwnedModel $record): Response
    {
        return $this->view($user, $record);
    }
}
