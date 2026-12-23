<?php

namespace App\Models;

use App\Enums\ApplicationDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use LogicException;

/**
 * A PDF made for an approved version. It never changes. Created only by
 * ApplicationFiles.
 *
 * The bytes are in the database, not in a folder: they are saved together with
 * the approval, disappear with the account and have no address of their own.
 *
 * @property int $id
 * @property int $application_draft_id
 * @property ApplicationDocument $document
 * @property string $content_hash ApplicationDraft::contentHash() of what it shows
 * @property string $template DocumentPdf::TEMPLATE at the time
 * @property string $name
 * @property string $body The PDF in base64, which every database keeps as it is
 * @property CarbonImmutable $created_at
 */
#[Fillable(['application_draft_id', 'document', 'content_hash', 'template', 'name', 'body', 'created_at'])]
#[Hidden(['body'])]
class ApplicationFile extends UserOwnedModel
{
    public $timestamps = false;

    protected static function booted(): void
    {
        parent::booted();

        static::updating(fn () => throw new LogicException('The file of an approved version cannot change.'));
    }

    public function contents(): string
    {
        return (string) base64_decode($this->body, true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document' => ApplicationDocument::class,
            'created_at' => 'datetime',
        ];
    }
}
