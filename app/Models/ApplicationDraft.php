<?php

namespace App\Models;

use App\Enums\DraftLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of the CV, letter and email of an application. SaveApplicationDraft
 * describes the content.
 *
 * @property int $id
 * @property int $application_id
 * @property int $version Counts from 1 in each application.
 * @property DraftLanguage $language
 * @property array<string, mixed> $content
 * @property array<string, array{kind: string, parent_id: string|null, data: array<string, mixed>}> $facts A copy, by ID, of every fact the AI could use. The content says which ones it did.
 * @property int $prompt_version
 * @property string|null $provider
 * @property string|null $model
 * @property CarbonImmutable $created_at
 * @property-read Application $application
 */
#[Fillable(['version', 'language', 'content', 'facts', 'prompt_version', 'provider', 'model'])]
class ApplicationDraft extends UserOwnedModel
{
    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'language' => DraftLanguage::class,
            'content' => 'array',
            'facts' => 'array',
        ];
    }
}
