<?php

namespace App\Actions;

use App\Concerns\CareerFactValidationRules;
use App\Enums\CareerFactKind;
use App\Exceptions\InvalidHelperTaskResult;
use App\Models\CareerImport;
use App\Models\CareerProposal;
use App\Models\HelperTask;
use App\Support\CvQuotes;
use Illuminate\Support\Facades\Validator;

/**
 * Turns the answer of the AI about a CV into proposals. A quote is kept only
 * when it really is in the CV. What a fact lacks is left for the person: only
 * optional values that make no sense are dropped here.
 */
class SaveCareerProposals
{
    use CareerFactValidationRules;

    /**
     * @param  array<string, mixed>  $result  Fits the result schema
     *
     * @throws InvalidHelperTaskResult
     */
    public function handle(HelperTask $task, array $result): void
    {
        $import = CareerImport::query()->lockForUpdate()->whereKey($task->input?->import_id)->first();

        if ($import === null || $import->read_at !== null) {
            throw new InvalidHelperTaskResult('The import is gone or was read before.');
        }

        $quotes = new CvQuotes((string) $task->input?->cv);
        $position = 0;
        $seen = [];

        $save = function (CareerFactKind $kind, ?array $item, ?CareerProposal $parent = null) use ($import, $quotes, &$position, &$seen): ?CareerProposal {
            $data = $item === null ? [] : $this->data($kind, $item);
            $key = $kind->value.$parent?->id.mb_strtolower((string) json_encode($data));

            if (array_filter($data, fn (mixed $value) => $value !== null && $value !== []) === [] || ($kind !== CareerFactKind::Experience && isset($seen[$key]))) {
                return null;
            }

            $seen[$key] = true;
            $quote = trim((string) $item['quote']);

            return $import->proposals()->create([
                'kind' => $kind,
                'parent_id' => $parent?->id,
                'data' => $data,
                'quote' => $quotes->has($quote) ? $quote : null,
                'position' => ++$position,
            ]);
        };

        $save(CareerFactKind::Contact, $result['contact']);
        $save(CareerFactKind::Summary, $result['summary']);

        foreach ($result['experiences'] as $experience) {
            $parent = $save(CareerFactKind::Experience, $experience);

            foreach ($parent === null ? [] : $experience['achievements'] as $achievement) {
                $save(CareerFactKind::Achievement, $achievement, $parent);
            }
        }

        foreach ([
            'education' => CareerFactKind::Education,
            'skills' => CareerFactKind::Skill,
            'languages' => CareerFactKind::Language,
            'certifications' => CareerFactKind::Certification,
            'projects' => CareerFactKind::Project,
            'links' => CareerFactKind::Link,
        ] as $list => $kind) {
            foreach ($result[$list] as $item) {
                $save($kind, $item);
            }
        }

        $save(CareerFactKind::Preferences, $result['preferences']);
        $import->update(['read_at' => now()]);
    }

    /**
     * Every field of the kind, null when the CV does not have it. Only the
     * person writes the English names.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function data(CareerFactKind $kind, array $item): array
    {
        $data = [];

        foreach (array_keys($this->careerFactRules($kind, [])) as $field) {
            if (! str_contains($field, '.')) {
                $data[$field] = str_ends_with($field, '_en') ? null : $this->tidy($item[$field] ?? null);
            }
        }

        // CVs often leave out the scheme.
        if (is_string($data['url'] ?? null) && ! preg_match('~^[a-z][a-z0-9+.-]*:~i', $data['url'])) {
            $data['url'] = "https://{$data['url']}";
        }

        $invalid = Validator::make($data, $this->careerFactRules($kind, $data))->errors();

        // A date is never dropped: without its end, a job would still go on.
        foreach (['phone', 'url'] as $field) {
            if (array_key_exists($field, $data) && $invalid->has($field)) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    private function tidy(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map($this->tidy(...), $value), fn (mixed $item) => $item !== null));
        }

        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
