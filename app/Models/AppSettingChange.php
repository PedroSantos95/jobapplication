<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change of an AppSetting. Never edited.
 *
 * @property int $id
 * @property string $key
 * @property mixed $value What it became
 * @property int|null $changed_by Empty once that account is deleted.
 * @property Carbon $created_at
 * @property-read User|null $author
 */
class AppSettingChange extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
