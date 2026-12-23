<?php

namespace App\Actions;

use App\Enums\ApplicationState;
use App\Enums\DraftLanguage;
use App\Enums\HelperTaskState;
use App\Exceptions\ApplicationNotReady;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\TailorApplication;
use App\Models\Application;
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

    public function __construct(private HelperTaskQueue $queue) {}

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
     *
     * @throws ApplicationNotReady
     */
    public function again(Application $application, DraftLanguage $language): bool
    {
        $this->ensureReady();
        $this->queue->releaseExpired();

        return DB::transaction(function () use ($application, $language): bool {
            // One request at a time, so a double click asks once.
            $application = Application::query()->lockForUpdate()->findOrFail($application->id);
            $last = $application->helperTask;

            if ($last !== null && in_array($last->state, [HelperTaskState::Queued, HelperTaskState::Running], true)) {
                return false;
            }

            if ($last?->state === HelperTaskState::WaitingForUser) {
                $this->queue->cancel($last);
            }

            $this->ask($application, $language);

            return true;
        });
    }

    private function ask(Application $application, DraftLanguage $language): void
    {
        $application->update([
            'language' => $language,
            'helper_task_id' => $this->addTask($application, $language)->id,
        ]);
    }

    private function addTask(Application $application, DraftLanguage $language): HelperTask
    {
        $version = TailorApplication::PROMPT_VERSION;
        $profile = CareerProfile::current()->confirmedData();

        return $this->queue->add(TailorApplication::NAME, [
            'application_id' => $application->id,
            'language' => $language->value,
            'prompt_version' => $version,
            'instructions' => str_replace(
                ':language',
                $language->promptName(),
                trim(File::get(resource_path('prompts/'.TailorApplication::NAME."/v{$version}.md"))),
            ),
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

    private function ensureReady(): void
    {
        ['missing' => $missing, 'helper' => $helper] = $this->readiness();

        if ($missing !== [] || $helper === 'none') {
            throw new ApplicationNotReady;
        }
    }
}
