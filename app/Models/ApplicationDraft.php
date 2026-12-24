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
 * @property int|null $edited_from The version the person changed to make this one. Null when the AI wrote it.
 * @property string|null $request What the person asked the AI to change.
 * @property string|null $provider
 * @property string|null $model
 * @property CarbonImmutable $created_at
 * @property-read Application $application
 */
#[Fillable(['version', 'language', 'content', 'facts', 'prompt_version', 'provider', 'model', 'edited_from', 'request'])]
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
     * The letter or the email as plain text.
     *
     * @param  'letter'|'email'  $part
     */
    public function messageText(string $part): string
    {
        $message = $this->content[$part];
        $paragraphs = array_map(
            fn (array $sentences) => implode(' ', array_column($sentences, 'text')),
            $message['paragraphs'],
        );

        return implode("\n\n", [$message['greeting'], ...$paragraphs, "{$message['closing']}\n{$message['signature']}"]);
    }

    /**
     * Changes when anything the company would read changes. The order of the
     * keys does not count, because a database may not keep it.
     */
    public function contentHash(): string
    {
        $content = ['language' => $this->language->value, 'content' => $this->content];
        $sort = function (array &$value) use (&$sort): void {
            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as &$item) {
                if (is_array($item)) {
                    $sort($item);
                }
            }
        };
        $sort($content);

        return hash('sha256', json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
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
