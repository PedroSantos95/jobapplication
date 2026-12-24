<?php

namespace App\Models;

use App\Concerns\KeepsFile;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A CV being turned into facts of the profile. A person has one at a time.
 * Deleting it also deletes the file and the proposals still to decide.
 *
 * @property int $id
 * @property string|null $helper_task_id
 * @property string|null $file_path Empty for pasted text and once the file is deleted.
 * @property string|null $file_name As the person called it.
 * @property Carbon|null $read_at When the proposals arrived.
 * @property-read HelperTask|null $helperTask
 */
#[Fillable(['helper_task_id', 'file_path', 'file_name', 'read_at'])]
class CareerImport extends UserOwnedModel
{
    use KeepsFile;

    public const string FOLDER = 'career-imports';

    /**
     * @return BelongsTo<HelperTask, $this>
     */
    public function helperTask(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class);
    }

    /**
     * @return HasMany<CareerProposal, $this>
     */
    public function proposals(): HasMany
    {
        return $this->hasMany(CareerProposal::class)->orderBy('position')->orderBy('id');
    }

    public function deleteFile(): void
    {
        $this->eraseFile();
        $this->update(['file_path' => null, 'file_name' => null]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
