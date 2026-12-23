<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UserOwnedModel;
use Illuminate\Auth\Access\Response;

/**
 * Base policy for user-owned records. The owner reads and writes.
 *
 * The query scope already hides other people's records. This denies them
 * again, as 404, when one arrives another way.
 */
abstract class UserOwnedPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, UserOwnedModel $record): Response
    {
        return $this->owns($user, $record);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, UserOwnedModel $record): Response
    {
        return $this->owns($user, $record);
    }

    public function delete(User $user, UserOwnedModel $record): Response
    {
        return $this->owns($user, $record);
    }

    protected function owns(User $user, UserOwnedModel $record): Response
    {
        return $record->user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
