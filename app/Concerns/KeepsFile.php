<?php

namespace App\Concerns;

use App\Support\PersonalData;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * For a record of a person with a file in private storage, in `file_path`.
 * Deleting the record deletes the file. The class says where in the constant
 * FOLDER, and is listed in PersonalData::FILES.
 *
 * @see PersonalData
 */
trait KeepsFile
{
    protected static function bootKeepsFile(): void
    {
        static::deleted(fn (self $record) => $record->eraseFile());
    }

    /**
     * Private: no address leads to it except the route that checks the owner.
     */
    public static function disk(): FilesystemAdapter
    {
        return Storage::disk('local');
    }

    public static function folder(int $userId): string
    {
        return self::FOLDER."/{$userId}";
    }

    private function eraseFile(): void
    {
        // Never say a file is gone while it is still there.
        if ($this->file_path !== null && ! self::disk()->delete($this->file_path) && self::disk()->exists($this->file_path)) {
            throw new RuntimeException(sprintf('The file of %s %d could not be deleted.', self::class, $this->id));
        }
    }
}
