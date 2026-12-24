<?php

namespace App\Models;

use App\Enums\FormQuestionKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An answer the person agreed to use again when any application form asks the
 * same question. It is encrypted, because it may say anything about them.
 *
 * @property int $id
 * @property string $question_key
 * @property FormQuestionKind $kind
 * @property string $question As the form had it, or as the person wrote it. Untrusted text.
 * @property list<string> $values
 * @property Carbon $updated_at
 */
#[Fillable(['question_key', 'kind', 'question', 'values'])]
class SavedAnswer extends UserOwnedModel
{
    /**
     * Keep it, in place of an earlier answer to the same question.
     *
     * @param  list<string>  $values
     */
    public static function remember(string $question, FormQuestionKind $kind, array $values): void
    {
        self::query()->updateOrCreate(
            ['question_key' => self::key($question, $kind)],
            ['kind' => $kind, 'question' => $question, 'values' => $values],
        );
    }

    /**
     * As the pages show them, the last changed first.
     *
     * @return list<array<string, mixed>>
     */
    public static function listed(): array
    {
        return array_values(self::query()->latest('updated_at')->latest('id')->get()
            ->map(fn (self $answer) => $answer->only(['id', 'question', 'kind', 'values', 'updated_at']))
            ->all());
    }

    /**
     * Equal for the same question, without counting accents, case, spaces and
     * the marks at its end. `helper/src/forms/answers.ts` compares them the
     * same way.
     */
    public static function key(string $question, FormQuestionKind $kind): string
    {
        $text = preg_replace('/[\s?:*.]+$/', '', Str::squish(Str::lower(Str::ascii($question))));

        return hash('sha256', "{$kind->value}\n{$text}");
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => FormQuestionKind::class,
            'question' => 'encrypted',
            'values' => 'encrypted:array',
        ];
    }
}
