<?php

namespace App\Actions;

use App\Models\GmailConnection;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\PersonalData;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The only way to delete an account. Everything in PersonalData goes at once,
 * together with every way in. What depends on something else, such as Google,
 * may fail: then an empty account stays, that nobody can use, until the
 * schedule finishes. Each step may run again.
 */
class DeleteAccount
{
    public function __construct(private CurrentUser $currentUser, private GmailAccess $gmail) {}

    /**
     * @return bool False when something is left for the schedule
     */
    public function handle(User $user): bool
    {
        // From here on there is no way back. If it fails, nothing changed.
        $this->clear($user->id);

        return $this->finish($user->id);
    }

    /** Try again what is left of every deleted account. */
    public function finishAll(): void
    {
        User::query()->whereNotNull('deletion_requested_at')->pluck('id')->each(fn (int $id) => $this->finish($id));
    }

    /**
     * While an export is being written, or the same account is being deleted
     * elsewhere, it waits.
     */
    private function finish(int $userId): bool
    {
        try {
            return (bool) ExportPersonalData::lock($userId)->get(function () use ($userId): bool {
                // A request that was under way may have added something.
                $user = $this->clear($userId);

                if ($user === null) {
                    return true;
                }

                $filesGone = $this->deleteFiles($userId);
                $accessEnded = $this->currentUser->run($user, fn () => $this->gmail->end());

                return $filesGone && $accessEnded && $user->delete();
            });
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Delete the records, and leave of the account only what finishing needs.
     */
    private function clear(int $userId): ?User
    {
        return DB::transaction(function () use ($userId): ?User {
            $user = User::query()->lockForUpdate()->find($userId);

            if ($user === null) {
                return null;
            }

            foreach (array_keys(PersonalData::RECORDS) as $model) {
                // Ending the access needs its token.
                if ($model !== GmailConnection::class) {
                    // Not through the models: some never allow a deletion.
                    DB::table((new $model)->getTable())->where('user_id', $userId)->delete();
                }
            }

            DB::table('passkeys')->where('user_id', $userId)->delete();
            DB::table('sessions')->where('user_id', $userId)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('app_setting_changes')->where('changed_by', $userId)->update(['changed_by' => null]);

            $user->forceFill([
                'name' => '',
                // Free to register again. This one can receive nothing.
                'email' => "{$userId}@deleted.invalid",
                'email_verified_at' => null,
                'password' => null,
                'google_id' => null,
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'is_admin' => false,
                'ai_provider' => null,
                'follow_up_days' => null,
                'deletion_requested_at' => $user->deletion_requested_at ?? now(),
            ])->save();

            return $user;
        });
    }

    private function deleteFiles(int $userId): bool
    {
        $done = true;

        foreach (PersonalData::FILES as $model) {
            $folder = $model::folder($userId);
            $model::disk()->deleteDirectory($folder);

            if ($model::disk()->directoryExists($folder)) {
                report(new RuntimeException("The folder {$folder} could not be deleted."));
                $done = false;
            }
        }

        return $done;
    }
}
