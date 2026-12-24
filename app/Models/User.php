<?php

namespace App\Models;

use App\Actions\DeleteAccount;
use App\Enums\AiProvider;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use LogicException;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property string|null $google_id
 * @property bool $is_admin Set only by the `admin:grant` command.
 * @property AiProvider|null $ai_provider The AI for new requests. Read it with `CurrentUser::ai()`.
 * @property int|null $follow_up_days Days without an answer before a reminder. Read it with `FollowUps::days()`.
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $deletion_requested_at Written only by DeleteAccount.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'google_id', 'deletion_requested_at'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected $attributes = ['is_admin' => false];

    protected static function booted(): void
    {
        // The database deletes the records, but knows nothing of the files or
        // of the permission at Google.
        static::deleting(fn (self $user) => $user->isBeingDeleted() ?: throw new LogicException(
            sprintf('Delete an account only through %s.', DeleteAccount::class),
        ));
    }

    /**
     * Whether its owner deleted it and something could not be finished yet.
     * Nobody may use it any more.
     */
    public function isBeingDeleted(): bool
    {
        return $this->deletion_requested_at !== null;
    }

    /**
     * An account created with Google has no password until its owner sets one.
     */
    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ai_provider' => AiProvider::class,
            'deletion_requested_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'follow_up_days' => 'integer',
            'is_admin' => 'boolean',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
