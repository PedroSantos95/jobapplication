<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The only way to become an administrator. Nothing in the website sets it.
 */
class GrantAdmin extends Command
{
    protected $signature = 'admin:grant {email : The email of an existing account}';

    protected $description = 'Make someone an administrator of this installation';

    public function handle(): int
    {
        $user = User::query()->firstWhere('email', Str::lower(trim($this->argument('email'))));

        if ($user === null) {
            $this->error(__('admin.grant_unknown'));

            return self::FAILURE;
        }

        // Otherwise whoever registered the address first would get the role.
        if (! $user->hasVerifiedEmail()) {
            $this->error(__('admin.grant_unverified'));

            return self::FAILURE;
        }

        $user->forceFill(['is_admin' => true])->save();
        $this->info(__('admin.granted', ['email' => $user->email]));

        return self::SUCCESS;
    }
}
