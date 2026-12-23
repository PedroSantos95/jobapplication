<?php

namespace App\Actions;

use App\Exceptions\InvalidHelperTaskResult;
use App\Models\FitAssessment;
use App\Models\HelperTask;
use App\Support\CvQuotes;
use App\Support\DraftFacts;
use App\Support\FitScore;
use Illuminate\Support\Arr;

/**
 * Checks what the AI found about each job and works out the score. The only
 * place that completes an assessment.
 *
 * @phpstan-import-type Requirement from FitAssessment
 */
class SaveFitAssessments
{
    /**
     * @param  array<string, mixed>  $result
     *
     * @throws InvalidHelperTaskResult
     */
    public function handle(HelperTask $task, array $result): void
    {
        $input = json_decode((string) json_encode($task->input), true);
        $facts = new DraftFacts($input['profile']['contact'], $input['profile']);
        $adverts = array_column($input['jobs'], null, 'id');
        $answers = array_column($result['jobs'], null, 'id');

        if (count($result['jobs']) !== count($adverts) || array_diff_key($adverts, $answers) !== []) {
            throw new InvalidHelperTaskResult('The result is not about the jobs that were given.');
        }

        // A job deleted in the meantime took its assessment with it.
        foreach (FitAssessment::query()->whereKey(array_keys($adverts))->get() as $assessment) {
            $advert = new CvQuotes(implode("\n", Arr::only($adverts[$assessment->id], ['title', 'company', 'description'])));
            $answer = $answers[$assessment->id];
            $requirements = array_values(array_map(fn (array $requirement) => $this->checked($requirement, $advert, $facts), $answer['requirements']));
            $cited = array_merge(...array_column($requirements, 'fact_ids'));

            $assessment->update([
                'assessed_at' => now(),
                'score' => FitScore::of($requirements),
                'recommendation' => FitScore::recommendation($requirements, $assessment->rules['conflicts']),
                'result' => [
                    'requirements' => $requirements,
                    'questions' => array_map(fn (array $question) => [
                        'text' => $question['text'],
                        'quote' => $this->found($question['quote'], $advert),
                    ], $answer['questions']),
                ],
                'facts' => $this->withParents(array_intersect_key($facts->all(), array_flip($cited)), $facts),
                'provider' => $task->ai_provider?->value,
                'model' => $task->ai_model,
            ]);
        }
    }

    /**
     * What the advert does not say, or no fact supports, is not compared.
     *
     * @param  array<string, mixed>  $requirement  As in the result schema
     * @return Requirement
     */
    private function checked(array $requirement, CvQuotes $advert, DraftFacts $facts): array
    {
        $ids = array_values(array_unique($requirement['fact_ids']));
        array_map($facts->get(...), $ids);
        $quote = $this->found($requirement['quote'], $advert);
        $claimed = in_array($requirement['status'], ['met', 'partial'], true);

        return [
            'text' => $requirement['text'],
            'quote' => $quote,
            'importance' => $requirement['importance'],
            'status' => $quote === null || ($claimed && $ids === []) ? 'unclear' : $requirement['status'],
            'fact_ids' => $claimed ? $ids : [],
        ];
    }

    private function found(?string $quote, CvQuotes $advert): ?string
    {
        return $quote !== null && $advert->has($quote) ? $quote : null;
    }

    /**
     * An achievement is shown with the job it belongs to.
     *
     * @param  array<string, array{kind: string, parent_id: string|null, data: array<string, mixed>}>  $cited
     * @return array<string, array{kind: string, parent_id: string|null, data: array<string, mixed>}>
     */
    private function withParents(array $cited, DraftFacts $facts): array
    {
        foreach (array_filter(array_column($cited, 'parent_id')) as $id) {
            $cited[$id] = $facts->get($id);
        }

        return $cited;
    }
}
