<?php

namespace App\Models;

use App\Concerns\KeepsFile;
use Carbon\CarbonImmutable;

/**
 * A copy of everything the app keeps about a person, for them to download. A
 * person has one at a time. Written only by ExportPersonalData.
 *
 * @property int $id
 * @property string|null $file_path
 * @property int|null $size In bytes.
 * @property int $attempts
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $expires_at When the file is deleted.
 * @property CarbonImmutable|null $failed_at When the app stopped trying.
 * @property CarbonImmutable $created_at
 */
class DataExport extends UserOwnedModel
{
    use KeepsFile;

    public const string FOLDER = 'data-exports';

    /**
     * @return 'preparing'|'ready'|'failed'|'expired'
     */
    public function state(): string
    {
        return match (true) {
            $this->failed_at !== null => 'failed',
            $this->ready_at === null => 'preparing',
            $this->expires_at?->isFuture() === true => 'ready',
            default => 'expired',
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ready_at' => 'datetime', 'expires_at' => 'datetime', 'failed_at' => 'datetime'];
    }
}
