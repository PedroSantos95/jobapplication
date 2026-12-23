<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;

/**
 * The person's permission to send email from their Gmail. Read and changed
 * only by GmailAccess. The tokens are encrypted, and gone once Google refuses
 * them.
 *
 * @property int $id
 * @property string|null $refresh_token
 * @property string|null $access_token
 * @property CarbonImmutable|null $access_expires_at
 * @property CarbonImmutable $connected_at
 * @property CarbonImmutable|null $lost_at When Google stopped accepting it, so the person has to connect again.
 */
#[Fillable(['refresh_token', 'access_token', 'access_expires_at', 'connected_at', 'lost_at'])]
#[Hidden(['refresh_token', 'access_token'])]
class GmailConnection extends UserOwnedModel
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'access_token' => 'encrypted',
            'access_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'lost_at' => 'datetime',
        ];
    }
}
