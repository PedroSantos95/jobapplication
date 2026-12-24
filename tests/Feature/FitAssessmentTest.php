<?php

namespace Tests\Feature;

use App\Enums\FitRecommendation;
use App\Enums\HelperTaskState;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\CareerFact;
use App\Models\FitAssessment;
use App\Models\HelperTask;
use App\Models\JobPosting;
use App\Support\CurrentUser;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\ApplicationTestCase;

class FitAssessmentTest extends ApplicationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->job->update(['description' => self::ADVERT.' Também PHP e Laravel.']);
    }

    public function test_a_job_is_assessed_with_reasons(): void
    {
        $this->getReady();
        $this->assess($this->job)->assertRedirect();
        $this->answerJobs([
            $this->requirement('PHP', 'met', ['php']),
            $this->requirement('Laravel', 'partial', ['faster']),
            $this->requirement('Kubernetes', 'missing'),
            $this->requirement('Equipa', 'unclear'),
        ], [['text' => 'Quantas pessoas tem a equipa?', 'quote' => 'uma pessoa para a equipa']])->assertOk();

        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
            ->where('fit.score', 50)
            ->where('fit.recommendation', 'maybe')
            ->where('fit.outdated', false)
            ->where('fit.assessed_at', '2027-01-15T12:00:00.000000Z')
            ->where('fit.requirements.0.quote', 'PHP')
            ->where('fit.requirements.0.fact_ids', [$this->ids['php']])
            ->where("fit.facts.{$this->ids['php']}.data.name", 'PHP')
            // An achievement comes with its job, and nothing else is copied.
            ->has('fit.facts', 3)
            ->where("fit.facts.{$this->ids['one']}.data.employer", 'Empresa Um')
            ->where('fit.questions.0.quote', 'uma pessoa para a equipa')
            ->where('fit.confirm', ['work_mode_unknown', 'place_unknown', 'salary_unknown'])
            ->where('fitTask', null));

        $assessment = FitAssessment::query()->sole();
        $this->assertSame(['claude', 'claude-falso', 1], [$assessment->provider, $assessment->model, $assessment->prompt_version]);
    }

    public function test_codex_can_assess_it_and_a_stopped_request_can_go_to_the_other_ai(): void
    {
        $this->getReady();
        $this->assess($this->job);
        $task = HelperTask::query()->sole();
        app(HelperTaskQueue::class)->cancel($task);
        $this->post(route('jobs.fit'), ['jobs' => [$this->job->id], 'ai' => 'gemini'])->assertSessionHasErrors('ai');
        $this->post(route('jobs.fit'), ['jobs' => [$this->job->id], 'ai' => 'codex']);

        $versions = ['capabilities' => ['ai'], 'versions' => ['assess_fit' => [1]]];
        $task = $this->callApi('tasks/next', [...$versions, 'ai' => ['claude' => 'ready', 'codex' => 'ready']])->assertJsonPath('task.ai_provider', 'codex')->json('task');
        $this->callApi("tasks/{$task['id']}/stop", ['attempt' => 1, 'state' => 'queued', 'error_code' => 'ai_limit'])->assertOk();
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('ai.default', 'claude')->where('jobs.0.fit_task.ai_provider', 'codex'));
        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
            ->where('fitTask.id', $task['id'])->where('fitTask.error_code', 'ai_limit')->where('fitTask.other_ai', 'claude'));

        // Back to Codex, which answers this time.
        $this->travel(31)->minutes();
        $this->post(route('helper-tasks.ai', $task['id']), ['ai' => 'claude']);
        $this->post(route('helper-tasks.ai', $task['id']), ['ai' => 'codex']);
        $task = $this->callApi('tasks/next', [...$versions, 'ai' => ['codex' => 'ready']])->json('task');
        $this->callApi("tasks/{$task['id']}/result", [
            'attempt' => 2, 'provider' => 'codex', 'model' => 'gpt-falso',
            'result' => ['jobs' => [['id' => $task['input']['jobs'][0]['id'], 'requirements' => [$this->requirement('PHP', 'met', ['php'])], 'questions' => []]]],
        ])->assertOk();

        $assessment = FitAssessment::query()->whereNotNull('assessed_at')->sole();
        $this->assertSame(['codex', 'gpt-falso', 100], [$assessment->provider, $assessment->model, $assessment->score]);
    }

    public function test_the_ai_gets_the_advert_as_data_and_no_private_facts(): void
    {
        $this->getReady();
        $this->assess($this->job);

        $input = HelperTask::query()->sole()->input;
        $sent = (string) json_encode($input, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Today is 2027-01-15.', $input?->instructions);
        $this->assertStringNotContainsString('doutoramento', $input->instructions);
        $this->assertStringContainsString('doutoramento', $input->jobs[0]->description);
        $this->assertStringContainsString('Lisboa', $sent);

        foreach (['Ana Exemplo', 'ana@example.com', '210 000 000', '42000'] as $private) {
            $this->assertStringNotContainsString($private, $sent);
        }
    }

    public function test_several_jobs_share_tasks_of_a_limited_size(): void
    {
        $this->getReady();
        $jobs = [$this->job, ...array_map(fn (int $number) => $this->addJob("Vaga {$number}"), range(1, 6))];
        $long = $this->addJob('Longa', str_repeat('PHP ', 12000));
        $this->assess(...$jobs, ...[$long]);

        $sizes = HelperTask::query()->oldest('id')->get()->map(fn (HelperTask $task) => count($task->input->jobs ?? []));
        $this->assertSame([5, 3], $sizes->all());

        // A second one that does not fit in the same task.
        $longer = [$this->addJob('Longa 2', str_repeat('PHP ', 12000)), $this->addJob('Longa 3', str_repeat('PHP ', 12000))];
        $this->assess(...$longer);
        $this->assertDatabaseCount('helper_tasks', 4);

        $this->answerJobs([$this->requirement('PHP', 'met', ['php'])])->assertOk();
        $this->assertSame(5, FitAssessment::query()->whereNotNull('assessed_at')->count());
    }

    public function test_the_list_shows_the_score_and_sorts_by_it(): void
    {
        $this->getReady();
        $poor = $this->addJob('Má');
        $none = $this->addJob('Sem avaliação');
        $vague = $this->addJob('Vaga');

        foreach ([[$this->job, 'met'], [$poor, 'missing'], [$vague, 'unclear']] as [$job, $status]) {
            $this->assess($job);
            $this->answerJobs([$this->requirement('PHP', $status, $status === 'met' ? ['php'] : [])])->assertOk();
        }

        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('sort', 'newest')->where('jobs.0.id', $vague->id)->where('jobs.1.fit', null));
        $this->get(route('jobs.index', ['sort' => 'fit']))->assertInertia(fn (Assert $page) => $page
            ->where('sort', 'fit')
            ->where('jobs', fn ($jobs) => $jobs->pluck('id')->all() === [$this->job->id, $poor->id, $vague->id, $none->id])
            ->where('jobs.0.fit', ['score' => 100, 'recommendation' => 'maybe', 'outdated' => false])
            ->where('jobs.1.fit', ['score' => 0, 'recommendation' => 'skip', 'outdated' => false])
            ->where('jobs.2.fit', ['score' => null, 'recommendation' => 'maybe', 'outdated' => false])
            ->missing('jobs.0.description'));
    }

    public function test_a_conflict_comes_from_the_rules_and_never_stops_an_application(): void
    {
        $this->getReady();
        CareerFact::query()->whereKey($this->ids['preferences'])->sole()
            ->update(['data' => ['excluded_locations' => ['Porto'], 'work_arrangement' => 'any', 'salary_amount' => null]]);
        $this->job->update(['location' => 'Porto', 'work_mode' => 'on_site']);
        $this->assess($this->job);
        // The rules do not wait for the AI, and it is not told about them.
        $this->assertSame([['code' => 'place_excluded', 'blocking' => true]], FitAssessment::query()->sole()->rules['conflicts']);
        $this->assertStringNotContainsString('excluded_locations', (string) json_encode(HelperTask::query()->sole()->input));

        $php = $this->requirement('PHP', 'met', ['php']);
        $this->answerJobs([$php, $php, $php])->assertOk();

        $assessment = FitAssessment::query()->sole();
        $this->assertSame([100, FitRecommendation::Skip], [$assessment->score, $assessment->recommendation]);
        $this->prepare()->assertRedirect(route('applications.show', Application::query()->sole()));
    }

    public function test_an_unknown_fact_or_another_job_refuses_the_answer(): void
    {
        $this->getReady();
        $this->assess($this->job);

        foreach ([
            fn (array $ids) => [['id' => $ids[0], 'requirements' => [[...$this->requirement('PHP', 'met'), 'fact_ids' => ['inventado']]], 'questions' => []]],
            fn (array $ids) => [['id' => $ids[0] + 1, 'requirements' => [], 'questions' => []]],
            fn (array $ids) => array_fill(0, 2, ['id' => $ids[0], 'requirements' => [], 'questions' => []]),
        ] as $attempt => $answer) {
            $task = HelperTask::query()->sole();

            if ($attempt > 0) {
                app(HelperTaskQueue::class)->retry($task);
            }

            $this->answerWith($answer, $attempt + 1)->assertUnprocessable();
            $this->assertSame('invalid_result', $task->refresh()->error_code);
            $this->assertNull(FitAssessment::query()->sole()->assessed_at);
        }

        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
            ->where('fit', null)->where('fitTask.state', 'failed'));
    }

    public function test_claims_without_support_do_not_count(): void
    {
        $this->getReady();
        $this->assess($this->job);
        $this->answerJobs([
            $this->requirement('PHP', 'met', ['php']),
            // Not in the advert.
            $this->requirement('Cobol', 'missing', quote: 'Cobol obrigatório'),
            // No fact.
            $this->requirement('Kubernetes', 'met'),
        ], [['text' => 'E o Cobol?', 'quote' => 'Cobol']])->assertOk();

        $assessment = FitAssessment::query()->sole();
        $this->assertSame(100, $assessment->score);
        $this->assertSame(['met', 'unclear', 'unclear'], array_column($assessment->result['requirements'] ?? [], 'status'));
        $this->assertNull($assessment->result['requirements'][1]['quote'] ?? null);
        $this->assertNull($assessment->result['questions'][0]['quote'] ?? null);
    }

    public function test_the_same_answer_gives_the_same_score_again(): void
    {
        $this->getReady();

        foreach ([1, 2] as $time) {
            $this->assess($this->job);
            $this->answerJobs([$this->requirement('PHP', 'met', ['php']), $this->requirement('Kubernetes', 'missing')])->assertOk();
            $this->assertDatabaseCount('fit_assessments', $time);
        }

        $this->assertSame([50, 50], FitAssessment::query()->pluck('score')->all());
        $this->assertSame(1, FitAssessment::query()->distinct()->count('profile_version'));
    }

    public function test_a_change_of_the_profile_or_the_advert_marks_the_score_as_out_of_date(): void
    {
        $this->getReady();
        $this->assess($this->job);
        // The version is the one of the request, not of the answer.
        $php = CareerFact::query()->findOrFail($this->ids['php']);
        $php->update(['data' => ['name' => 'PHP 8']]);
        $this->answerJobs([$this->requirement('PHP', 'met', ['php'])])->assertOk();
        $this->assertOutdated(true);

        $php->update(['data' => ['name' => 'PHP']]);
        $this->assertOutdated(false);

        // Neither says anything about the fit.
        CareerFact::query()->findOrFail($this->ids['contact'])->update(['data' => ['name' => 'Ana', 'email' => 'nova@example.com', 'phone' => null, 'location' => 'Lisboa']]);
        CareerFact::query()->findOrFail($this->ids['one'])->update(['position' => 90]);
        $this->assertOutdated(false);

        $preferences = CareerFact::query()->findOrFail($this->ids['preferences']);
        $before = $preferences->data;
        $preferences->update(['data' => [...$before, 'excluded_locations' => ['Porto']]]);
        $this->assertOutdated(true);
        $preferences->update(['data' => $before]);
        $this->assertOutdated(false);

        $this->job->update(['description' => 'Outro texto.']);
        $this->assertOutdated(true);
    }

    public function test_a_job_that_waits_is_not_asked_about_twice(): void
    {
        $this->getReady();
        $this->assess($this->job);
        $this->assess($this->job, $this->addJob('Outra'));

        $this->assertDatabaseCount('fit_assessments', 2);
        $this->assertDatabaseCount('helper_tasks', 2);
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page->where('jobs.1.fit_task.state', 'queued'));

        // One that was cancelled can be asked about again.
        HelperTask::query()->get()->each(fn (HelperTask $task) => app(HelperTaskQueue::class)->cancel($task));
        $this->assess($this->job);
        $this->assertSame(1, HelperTask::query()->where('state', HelperTaskState::Queued)->count());
    }

    public function test_it_needs_a_profile_and_a_helper(): void
    {
        $this->assess($this->job);
        $this->addProfile();
        $this->assess($this->job);
        $this->assertDatabaseCount('helper_tasks', 0);

        $this->link();
        $this->assess($this->job);
        $this->assertDatabaseCount('helper_tasks', 1);
    }

    public function test_the_selection_is_checked(): void
    {
        $this->getReady();

        foreach ([[], ['jobs' => []], ['jobs' => 'x'], ['jobs' => range(1, 21)]] as $data) {
            $this->post(route('jobs.fit'), $data)->assertSessionHasErrors('jobs');
        }

        $this->post(route('jobs.fit'), ['jobs' => [$this->job->id, $this->job->id]])->assertSessionHasErrors('jobs.0');
        $this->assertDatabaseCount('fit_assessments', 0);
    }

    public function test_nobody_reads_or_asks_about_the_jobs_of_others(): void
    {
        $this->getReady();
        $this->assess($this->job);
        $foreignId = app(CurrentUser::class)->run($this->user, fn () => FitAssessment::query()->sole()->id);

        $this->actingAs($this->other);
        $own = JobPosting::create(['source' => 'text', 'title' => 'Minha', 'company' => 'E', 'description' => 'PHP']);
        $this->addProfile();
        $this->link();

        $this->assess($this->job)->assertNotFound();
        $this->assess($own, $this->job)->assertNotFound();
        $this->get(route('jobs.show', $this->job))->assertNotFound();
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page->has('jobs', 1)->where('jobs.0.fit_task', null));
        $this->assertSame(0, FitAssessment::query()->count());

        // An answer that names the assessment of someone else.
        $this->assess($own);
        $this->answerWith(fn () => [['id' => $foreignId, 'requirements' => [], 'questions' => []]])->assertUnprocessable();
        $this->assertDatabaseMissing('fit_assessments', ['id' => $foreignId, 'assessed_at' => now()]);
    }

    private function addJob(string $title, string $description = 'Pedimos PHP.'): JobPosting
    {
        return JobPosting::create(['source' => 'text', 'title' => $title, 'company' => 'Empresa', 'description' => $description]);
    }

    private function assess(JobPosting ...$jobs): TestResponse
    {
        return $this->from(route('jobs.index'))->post(route('jobs.fit'), ['jobs' => array_column($jobs, 'id')]);
    }

    /**
     * Answer the next task, with the same requirements for each of its jobs.
     *
     * @param  list<array<string, mixed>>  $requirements
     * @param  list<array<string, mixed>>  $questions
     */
    private function answerJobs(array $requirements, array $questions = []): TestResponse
    {
        return $this->answerWith(fn (array $ids) => array_map(fn (int $id) => ['id' => $id, 'requirements' => $requirements, 'questions' => $questions], $ids));
    }

    /**
     * @param  callable(list<int>): list<array<string, mixed>>  $jobs
     */
    private function answerWith(callable $jobs, int $attempt = 1): TestResponse
    {
        $task = $this->callApi('tasks/next', ['capabilities' => ['ai'], 'versions' => ['assess_fit' => [1]]])->assertOk()->json('task');

        return $this->callApi("tasks/{$task['id']}/result", [
            'attempt' => $attempt, 'result' => ['jobs' => $jobs(array_column($task['input']['jobs'], 'id'))],
            'provider' => 'claude', 'model' => 'claude-falso',
        ]);
    }

    /**
     * @param  list<string>  $facts
     * @return array<string, mixed>
     */
    private function requirement(string $text, string $status, array $facts = [], ?string $quote = null): array
    {
        return [
            'text' => $text, 'quote' => $quote ?? $text, 'importance' => 'required', 'status' => $status,
            'fact_ids' => array_map(fn (string $fact) => $this->ids[$fact], $facts),
        ];
    }

    private function assertOutdated(bool $expected): void
    {
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page->where('jobs.0.fit.outdated', $expected));
        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page->where('fit.outdated', $expected));
    }
}
