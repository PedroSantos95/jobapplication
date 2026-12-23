<?php

namespace App\Actions;

use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Enums\CareerFactKind;
use App\Enums\DraftLanguage;
use App\Exceptions\ApplicationRefused;
use App\Exceptions\InvalidHelperTaskResult;
use App\Models\Application;
use App\Models\ApplicationDraft;
use App\Models\HelperTask;
use App\Support\DraftEdits;
use App\Support\DraftFacts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The only place that saves a version of an application: from the answer of the
 * AI with handle(), or from what the person typed with edit(). A new version
 * removes the approval of the one before.
 *
 * The AI only picks facts by ID and writes the texts between them. Names,
 * roles, employers, dates, qualifications and contacts are copied here from
 * the facts it was given. The content has:
 *
 * - `cv`: `contact`, `summary`, `experiences`, `projects`, `education`,
 *   `skills`, `languages`, `certifications` and `links`. Everything that comes
 *   from a fact has its `fact_id`, and experiences, projects and education
 *   have `lines`.
 * - `letter` and `email`: `greeting`, `paragraphs`, each a list of sentences,
 *   `closing` and `signature`. The email also has a `subject`.
 * - `missing_requirements`: what the advert asks for and the profile lacks.
 *
 * A line or sentence is a `text` with the `fact_ids` it relies on. After an
 * edit it may have none, and names, roles and contacts may differ from the
 * facts. DraftChecks lists both.
 */
class SaveApplicationDraft
{
    public function __construct(private ApplicationApprovals $approvals, private ApplicationStatus $status) {}

    /**
     * @param  array<string, mixed>  $result  Fits the result schema
     *
     * @throws InvalidHelperTaskResult
     */
    public function handle(HelperTask $task, array $result): ApplicationDraft
    {
        $input = json_decode(json_encode($task->input, JSON_THROW_ON_ERROR), true);
        $application = Application::query()->lockForUpdate()->whereKey($input['application_id'])->first()
            ?? throw new InvalidHelperTaskResult('The application is gone.');

        if (! $application->state->isEditable()) {
            throw new InvalidHelperTaskResult('The application was sent or given up.');
        }

        $language = DraftLanguage::from($input['language']);
        $facts = new DraftFacts($input['contact'], $input['profile']);

        return $this->add($application, [
            'language' => $language,
            'content' => $this->compose($result, $facts, $language),
            'facts' => $facts->all(),
            'prompt_version' => $input['prompt_version'],
            'provider' => $task->ai_provider?->value,
            'model' => $task->ai_model,
            'request' => $input['request'] ?? null,
        ], ApplicationEventSource::Helper);
    }

    /**
     * Save what the person changed as a new version. Without changes, an older
     * version becomes the newest one again.
     *
     * @param  int  $version  The one they started from
     * @param  int  $latest  The newest one they knew about
     * @param  array<string, mixed>|null  $changes  As in ApplicationEditRequest
     * @return ApplicationDraft The newest version, new only if something changed
     *
     * @throws ApplicationRefused
     */
    public function edit(Application $application, int $version, int $latest, ?array $changes = null): ApplicationDraft
    {
        try {
            return DB::transaction(function () use ($application, $version, $latest, $changes): ApplicationDraft {
                $application = $application->lockForChange();
                $newest = $application->drafts()->firstOrFail();

                if ($newest->version !== $latest) {
                    throw ApplicationRefused::newerVersion();
                }

                $base = $application->drafts()->where('version', $version)->firstOrFail();
                $draft = $base->replicate(['request']);
                $draft->content = $changes === null ? $base->content : DraftEdits::apply($base->content, $changes);

                if ($draft->contentHash() === $newest->contentHash()) {
                    return $newest;
                }

                return $this->add($application, [
                    ...$draft->only(['language', 'content', 'facts', 'prompt_version', 'provider', 'model']),
                    'edited_from' => $version,
                ], ApplicationEventSource::User);
            });
        } catch (UniqueConstraintViolationException) {
            // Another tab saved the same version number in the meantime.
            throw ApplicationRefused::newerVersion();
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function add(Application $application, array $values, ApplicationEventSource $source): ApplicationDraft
    {
        $this->approvals->remove($application, $source);
        $draft = $application->drafts()->create([
            'version' => (int) $application->drafts()->max('version') + 1,
            ...$values,
        ]);
        // The approval was removed on another copy of the record.
        $this->status->move($application->refresh(), ApplicationState::InReview, $source);

        return $draft;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function compose(array $result, DraftFacts $facts, DraftLanguage $language): array
    {
        $cv = $result['cv'];
        $contact = $facts->copyAll(CareerFactKind::Contact)[0];
        $message = fn (array $paragraphs) => [
            'greeting' => $language->greeting(),
            'paragraphs' => array_map(fn (array $paragraph) => $this->texts($paragraph['sentences'], $facts), $paragraphs),
            'closing' => $language->closing(),
            'signature' => $contact['name'],
        ];

        return [
            'cv' => [
                'contact' => $contact,
                'summary' => $this->texts($cv['summary'], $facts),
                'experiences' => $this->entries($cv['experiences'], CareerFactKind::Experience, $facts),
                'projects' => $this->entries($cv['projects'], CareerFactKind::Project, $facts),
                'education' => $this->entries($cv['education'], CareerFactKind::Education, $facts),
                'skills' => $this->named($cv['skills'], CareerFactKind::Skill, $facts),
                'languages' => $this->named($cv['languages'], CareerFactKind::Language, $facts),
                'certifications' => array_map(
                    fn (string $id) => $facts->copy($id, CareerFactKind::Certification),
                    array_values(array_unique($cv['certification_ids'])),
                ),
                'links' => $facts->copyAll(CareerFactKind::Link),
            ],
            'letter' => $message($result['letter']['paragraphs']),
            'email' => ['subject' => trim($result['email']['subject']), ...$message($result['email']['paragraphs'])],
            'missing_requirements' => array_map(trim(...), $result['missing_requirements']),
        ];
    }

    /**
     * Jobs, projects or courses, in the order of the profile.
     *
     * @param  list<array{fact_id: string, lines: list<array{text: string, fact_ids: list<string>}>}>  $entries
     * @return list<array<string, mixed>>
     */
    private function entries(array $entries, CareerFactKind $kind, DraftFacts $facts): array
    {
        $order = array_flip(array_keys($facts->all()));
        $found = [];

        foreach ($entries as ['fact_id' => $id, 'lines' => $lines]) {
            if (isset($found[$id])) {
                throw new InvalidHelperTaskResult('The result has the same entry twice.');
            }

            $entry = $facts->copy($id, $kind);
            // The description of a project or a course is a source. What the
            // CV says about it is in the lines.
            unset($entry['description']);
            $found[$id] = [...$entry, 'lines' => $this->texts($lines, $facts, $id)];
        }

        uksort($found, fn (string $a, string $b) => $order[$a] <=> $order[$b]);

        return array_values($found);
    }

    /**
     * Skills or languages, in the order of the AI. It may translate the name,
     * and DraftChecks shows the person every name that changed.
     *
     * @param  list<array{fact_id: string, name: string}>  $items
     * @return list<array<string, mixed>>
     */
    private function named(array $items, CareerFactKind $kind, DraftFacts $facts): array
    {
        $found = [];

        foreach ($items as ['fact_id' => $id, 'name' => $name]) {
            $found[$id] ??= [...$facts->copy($id, $kind), 'name' => trim($name)];
        }

        return array_values($found);
    }

    /**
     * @param  list<array{text: string, fact_ids: list<string>}>  $texts
     * @param  string|null  $entryId  The job, project or course they are under
     * @return list<array{text: string, fact_ids: list<string>}>
     */
    private function texts(array $texts, DraftFacts $facts, ?string $entryId = null): array
    {
        return array_map(function (array $text) use ($facts, $entryId): array {
            $ids = array_values(array_unique($text['fact_ids']));
            $about = array_map(fn (string $id) => $this->entryOf($id, $facts), $ids);

            // Otherwise what was done for one employer could move to another.
            if ($entryId !== null && array_values(array_unique(array_filter($about))) !== [$entryId]) {
                throw new InvalidHelperTaskResult('The result has a line under the wrong entry.');
            }

            return ['text' => trim($text['text']), 'fact_ids' => $ids];
        }, $texts);
    }

    /**
     * The job, project or course a fact belongs to, if any.
     */
    private function entryOf(string $id, DraftFacts $facts): ?string
    {
        $fact = $facts->get($id);

        return match (CareerFactKind::from($fact['kind'])) {
            CareerFactKind::Achievement => $fact['parent_id'],
            CareerFactKind::Experience, CareerFactKind::Project, CareerFactKind::Education => $id,
            default => null,
        };
    }
}
