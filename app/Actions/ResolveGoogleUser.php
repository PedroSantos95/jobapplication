<?php

namespace App\Actions;

use App\Models\User;
use App\Support\AllowedEmails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\AbstractUser as GoogleUser;

class ResolveGoogleUser
{
    public function __construct(private AllowedEmails $allowedEmails) {}

    /**
     * Find, link or create the account for a Google sign-in.
     *
     * @throws ValidationException when this person may not enter
     */
    public function handle(GoogleUser $googleUser): User
    {
        $email = Str::lower((string) $googleUser->getEmail());

        // Without this, anyone could claim an account by typing its email at Google.
        if (! filter_var($googleUser->getRaw()['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->refuse(__('google.unverified'));
        }

        $this->ensureAllowed($email);

        return DB::transaction(function () use ($googleUser, $email): User {
            $user = User::query()->firstWhere('google_id', $googleUser->getId());

            if ($user !== null) {
                $this->ensureAllowed($user->email);

                return $user;
            }

            $user = User::query()->firstWhere('email', $email);

            if ($user === null) {
                $user = new User([
                    'name' => Str::substr($googleUser->getName() ?: Str::before($email, '@'), 0, 255),
                    'email' => $email,
                ]);
            } elseif ($user->google_id !== null) {
                $this->refuse(__('google.other_account'));
            } elseif (! $user->hasVerifiedEmail()) {
                $this->removeUnprovenAccess($user);
            }

            $user->forceFill([
                'google_id' => $googleUser->getId(),
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            return $user;
        });
    }

    /**
     * Whoever registered this email never proved it is theirs. Google just
     * did, so every way in that existed before stops working.
     */
    private function removeUnprovenAccess(User $user): void
    {
        $user->forceFill([
            'password' => null,
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);
        $user->passkeys()->delete();
        DB::table(config('session.table'))->where('user_id', $user->id)->delete();
    }

    private function ensureAllowed(string $email): void
    {
        if (! $this->allowedEmails->allows($email)) {
            $this->refuse(__('access.refused', ['email' => $email]));
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['access' => $message]);
    }
}
