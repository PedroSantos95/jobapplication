<?php

namespace App\Actions;

use App\Enums\ApplicationState;
use App\Enums\DraftLanguage;
use App\Enums\HelperTaskState;
use App\Exceptions\ApplicationNotReady;
use App\Exceptions\ApplicationRefused;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\TailorApplication;
use App\Models\Application;
use App\Models\ApplicationDraft;
use App\Models\CareerProfile;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\JobPosting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The only place that creates applications and asks the AI to write them.
 */
class PrepareApplication
{
    /** A helper at work asks for tasks at least every 30 seconds. */
    private const int HELPER_AWAY_AFTER_MINUTES = 2;

    public function __construct(private HelperTaskQueue $queue, private ApplicationApprovals $approvals) {}

    /**
     * What stands in the way. Missing facts and no linked helper stop a
     * request. With a helper that is only away, the task waits for it.
     *
     * @return array{missing: list<string>, helper: 'none'|'away'|'ready'}
     */
    public function readiness(): array
    {
        $seenAfter = now()->subMinutes(self::HELPER_AWAY_AFTER_MINUTES);

        return [
            'missing' => CareerProfile::current()->missing(),
            'helper' => match (true) {
                Helper::query()->doesntExist() => 'none',
                Helper::query()->where('last_seen_at', '>=', $seenAfter)->doesntExist() => 'away',
                default => 'ready',
            },
        ];
    }

    /**
     * The application for a job. The first time it is created and the AI is
     * asked to write it. After that it is returned as it is.
     *
     * @throws ApplicationNotReady
     */
    public function handle(JobPosting $job, DraftLanguage $language): Application
    {
        $find = fn () => Application::query()->where('job_posting_id', $job->id)->first();
        $existing = $find();

        if ($existing !== null) {
            return $existing;
        }

        $this->ensureReady();

        try {
            return DB::transaction(function () use ($job, $language): Application {
                $application = Application::create([
                    'job_posting_id' => $job->id,
                    'state' => ApplicationState::Draft,
                    'language' => $language,
                    'job_title' => $job->title,
                    'job_company' => $job->company,
                    'job_url' => $job->url,
                    'job_description' => $job->description,
                ]);
                $this->ask($application, $language);

                return $application;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Created by another request in the meantime.
            return $find() ?? throw $exception;
        }
    }

    /**
     * Ask for one more version. False while the last request is still going.
     * With a request the AI starts from the newest version, and without one
     * from the profile alone. Asking removes the approval.
     *
     * @param  string|null  $request  What to change, in the words of the person
     *
     * @throws ApplicationNotReady
     * @throws ApplicationRefused
     */
    public function again(Application $application, DraftLanguage $language, ?string $request = null): bool
    {
        $this->ensureReady();
        $this->queue->releaseExpired();

        return DB::transaction(function () use ($application, $language, $request): bool {
            // One request at a time, so a double click asks once.
            $application = $application->lockForChange();
            $last = $application->helperTask;

            if ($application->isBeingWritten()) {
                return false;
            }

            if ($last?->state === HelperTaskState::WaitingForUser) {
                $this->queue->cancel($last);
            }

            $this->approvals->remove($application);
            $this->ask($application->refresh(), $language, $request);

            return true;
        });
    }

    private function ask(Application $application, DraftLanguage $language, ?string $request = null): void
    {
        $application->update([
            'language' => $language,
            'helper_task_id' => $this->addTask($application, $language, $request)->id,
        ]);
    }

    private function addTask(Application $application, DraftLanguage $language, ?string $request): HelperTask
    {
        $previous = $request === null ? null : $application->drafts()->first();
        $profile = CareerProfile::current()->confirmedData();

        return $this->queue->add(TailorApplication::NAME, [
            'application_id' => $application->id,
            'language' => $language->value,
            'prompt_version' => TailorApplication::PROMPT_VERSION,
            'instructions' => $this->instructions($language, $request),
            ...($request === null ? [] : ['request' => $request]),
            ...($previous === null ? [] : ['previous' => $this->asText($previous)]),
            'job' => [
                'title' => $application->job_title,
                'company' => $application->job_company,
                'description' => $application->job_description,
            ],
            // Copied into the documents by the app. The AI does not get it.
            'contact' => $profile['contact'],
            // The preferences stay out: they hold the expected salary.
            'profile' => [
                ...Arr::except($profile, ['contact', 'preferences']),
                'contact' => Arr::only($profile['contact'], ['id', 'location']),
            ],
        ]);
    }

    private function instructions(DraftLanguage $language, ?string $request): string
    {
        $file = resource_path('prompts/'.TailorApplication::NAME.'/v'.TailorApplication::PROMPT_VERSION.'.md');
        [$always, $onRequest] = explode('<!-- only when the person asked for changes -->', File::get($file));

        return strtr(trim($always).($request === null ? '' : "\n\n".trim($onRequest)), [
            ':language' => $language->promptName(),
            ':request' => (string) $request,
        ]);
    }

    /**
     * A version for the AI to start from, without contacts or signature.
     *
     * @return array{cv: string, letter: string, email: string}
     */
    private function asText(ApplicationDraft $draft): array
    {
        ['cv' => $cv, 'letter' => $letter, 'email' => $email] = $draft->content;
        $join = fn (array $texts) => implode(' ', array_column($texts, 'text'));
        $body = fn (array $message) => implode("\n\n", array_map($join, $message['paragraphs']));
        $names = fn (string $section) => implode(', ', array_column($cv[$section], 'name'));
        $blocks = ["summary: {$join($cv['summary'])}"];

        foreach (['experiences' => ['role', 'employer'], 'projects' => ['name'], 'education' => ['qualification', 'institution']] as $section => $fields) {
            foreach ($cv[$section] as $entry) {
                $blocks[] = implode("\n- ", [
                    "{$section}: ".implode(', ', Arr::only($entry, $fields)),
                    ...array_column($entry['lines'], 'text'),
                ]);
            }
        }

        foreach (['skills', 'languages', 'certifications'] as $section) {
            $blocks[] = "{$section}: {$names($section)}";
        }

        return [
            'cv' => implode("\n\n", $blocks),
            'letter' => $body($letter),
            'email' => "{$email['subject']}\n\n{$body($email)}",
        ];
    }

    private function ensureReady(): void
    {
        ['missing' => $missing, 'helper' => $helper] = $this->readiness();

        if ($missing !== [] || $helper === 'none') {
            throw new ApplicationNotReady;
        }
    }
}
