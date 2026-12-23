<?php

namespace App\Actions;

use App\Enums\AiProvider;
use App\Enums\HelperTaskState;
use App\Exceptions\ApplicationNotReady;
use App\HelperTasks\AssessFit;
use App\HelperTasks\HelperTaskQueue;
use App\Models\CareerProfile;
use App\Models\FitAssessment;
use App\Models\JobPosting;
use App\Support\FitRules;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The only place that asks how well jobs fit. The fixed rules run here, and
 * the AI is asked about several jobs at once, to use less of the plan.
 */
class RequestFitAssessments
{
    /** How many jobs a person may choose at once. */
    public const int MAX_JOBS = 20;

    /** Of one task, whose answer has to come within a few minutes. */
    private const int TASK_JOBS = 5;

    private const int TASK_CHARACTERS = 60000;

    public function __construct(private HelperTaskQueue $queue, private PrepareApplication $applications) {}

    /**
     * Returns how many jobs were asked about. One that already waits for an
     * answer is left out.
     *
     * @param  Collection<int, JobPosting>  $jobs
     * @param  AiProvider|null  $ai  Without one, the default of the person
     *
     * @throws ApplicationNotReady
     */
    public function handle(Collection $jobs, ?AiProvider $ai = null): int
    {
        ['missing' => $missing, 'helper' => $helper] = $this->applications->readiness();

        if ($missing !== [] || $helper === 'none') {
            throw new ApplicationNotReady;
        }

        $this->queue->releaseExpired();

        return DB::transaction(function () use ($jobs, $ai): int {
            // One request at a time, so a double click asks once.
            $profile = CareerProfile::query()->lockForUpdate()->findOrFail(CareerProfile::current()->id);
            $waiting = FitAssessment::query()
                ->whereIn('job_posting_id', $jobs->modelKeys())
                ->whereNull('assessed_at')
                ->whereHas('helperTask', fn ($query) => $query->whereIn('state', [HelperTaskState::Queued, HelperTaskState::Running]))
                ->pluck('job_posting_id');
            $jobs = $jobs->except($waiting->all());

            foreach ($this->inTasks($jobs) as $some) {
                $this->ask($some, $profile, $ai);
            }

            return $jobs->count();
        });
    }

    /**
     * @param  list<JobPosting>  $jobs
     */
    private function ask(array $jobs, CareerProfile $profile, ?AiProvider $ai): void
    {
        $version = $profile->version();
        $preferences = $profile->confirmedData()['preferences'];
        $assessments = array_map(fn (JobPosting $job) => FitAssessment::create([
            'job_posting_id' => $job->id,
            'profile_version' => $version,
            'advert_hash' => $job->advertHash(),
            'prompt_version' => AssessFit::PROMPT_VERSION,
            'rules' => FitRules::check($job, $preferences),
        ])->setRelation('job', $job), $jobs);

        $task = $this->queue->add(AssessFit::NAME, [
            'prompt_version' => AssessFit::PROMPT_VERSION,
            'instructions' => strtr(trim(File::get(resource_path('prompts/'.AssessFit::NAME.'/v'.AssessFit::PROMPT_VERSION.'.md'))), [
                ':today' => now('Europe/Lisbon')->format('Y-m-d'),
            ]),
            'jobs' => array_map(fn (FitAssessment $assessment) => [
                'id' => $assessment->id,
                ...$assessment->job->only(['title', 'company', 'description']),
            ], $assessments),
            'profile' => $profile->dataForAi(),
        ], $ai);

        foreach ($assessments as $assessment) {
            $assessment->update(['helper_task_id' => $task->id]);
        }
    }

    /**
     * @param  Collection<int, JobPosting>  $jobs
     * @return list<list<JobPosting>>
     */
    private function inTasks(Collection $jobs): array
    {
        $tasks = [];
        $characters = 0;

        foreach ($jobs as $job) {
            $length = mb_strlen($job->description);
            $last = array_key_last($tasks);

            if ($last === null || count($tasks[$last]) === self::TASK_JOBS || $characters + $length > self::TASK_CHARACTERS) {
                $tasks[] = [$job];
                $characters = $length;
            } else {
                $tasks[$last][] = $job;
                $characters += $length;
            }
        }

        return $tasks;
    }
}
