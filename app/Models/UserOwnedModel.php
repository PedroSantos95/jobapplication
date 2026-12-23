<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Base for every model that belongs to a user. Queries, including route model
 * binding, only see the current user's records. Without a current user they
 * see nothing.
 *
 * @property int|null $user_id Empty only in a shared record.
 * @property-read User $user
 */
abstract class UserOwnedModel extends Model
{
    /** Whether some records belong to nobody and everybody may read them. */
    protected const bool MAY_BE_SHARED = false;

    /** Whether this record belongs to nobody. */
    public function isShared(): bool
    {
        return false;
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OwnerScope(static::MAY_BE_SHARED));

        static::creating(function (self $model): void {
            if ($model->isShared()) {
                if ($model->user_id !== null) {
                    throw new LogicException(sprintf('A shared %s has no user.', $model::class));
                }

                return;
            }

            $currentId = app(CurrentUser::class)->id();

            $model->user_id ??= $currentId ?? throw new LogicException(
                sprintf('%s needs a user.', $model::class),
            );

            if ($currentId !== null && $model->user_id !== $currentId) {
                throw new LogicException(
                    sprintf('%s cannot be created for another user.', $model::class),
                );
            }
        });

        static::updating(function (self $model): void {
            if ($model->isDirty('user_id')) {
                throw new LogicException(
                    sprintf('%s cannot move to another user.', $model::class),
                );
            }
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
