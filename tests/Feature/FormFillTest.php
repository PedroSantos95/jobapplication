<?php

namespace Tests\Feature;

use App\Enums\ApplicationState;
use App\Enums\FormQuestionKind;
use App\Enums\HelperTaskState;
use App\Models\Application;
use App\Models\CareerProfile;
use App\Models\FormFill;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\SavedAnswer;
use App\Support\CurrentUser;
use App\Support\LinkedInIntegration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApplicationTestCase;

class FormFillTest extends ApplicationTestCase
{
    private const array RESULT = [
        'outcome' => 'filled', 'service' => 'greenhouse', 'captcha' => false, 'files' => ['cv'],
        'filled' => [['question' => 'Email', 'source' => 'profile']],
        'left' => [['question' => 'Declaro que é verdade', 'required' => true], ['question' => '', 'required' => false]],
    ];

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->application = $this->ask();
        $this->finish($this->answer())->assertOk();
        $this->approve();
    }

    public function test_it_is_offered_only_for_an_approved_application_with_a_form_elsewhere(): void
    {
        $this->assertOffered(true);

        foreach ([null, 'https://www.linkedin.com/jobs/view/4100000001', 'https://lnkd.in/abc', 'javascript:alert(1)'] as $url) {
            $this->application->forceFill(['job_url' => $url])->save();
            $this->assertOffered(false);
        }

        // The person knows where the form is.
        $this->application->forceFill(['form_url' => 'https://empresa.example/candidatura'])->save();
        $this->assertOffered(true);

        $this->delete(route('applications.reopen', $this->application));
        $this->assertOffered(false);
    }

    public function test_the_helper_gets_the_approved_files_and_nothing_about_pay(): void
    {
        SavedAnswer::remember('Tem carta de condução?', FormQuestionKind::Text, ['Sim']);
        $this->start()->assertRedirect(route('applications.show', $this->application));
        // A second click changes nothing.
        $this->start();
        $this->assertSame(1, $this->fills());
        $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill.task.state', 'queued')->where('form_fill.result', null));

        $task = $this->take()->assertJsonPath('task.linkedin_enabled', false);
        $input = $task->json('task.input');
        $this->assertSame(['url', 'files', 'contact', 'links', 'saved_answers'], array_keys($input));
        $this->assertSame('https://empresa.example/vaga', $input['url']);
        $this->assertStringStartsWith('%PDF', (string) base64_decode($input['files']['cv']['content']));
        $this->assertStringStartsWith('%PDF', (string) base64_decode($input['files']['letter']['content']));
        $this->assertSame('Ana Exemplo', $input['contact']['name']);
        $this->assertSame([['label' => 'Portefólio', 'url' => 'https://example.com/ana']], $input['links']);
        $this->assertSame([['question' => 'Tem carta de condução?', 'kind' => 'text', 'values' => ['Sim']]], $input['saved_answers']);
        $this->assertStringNotContainsString('42000', $task->getContent());
    }

    /** It is the same whether or not anybody turned LinkedIn on. */
    public function test_it_does_not_depend_on_linkedin(): void
    {
        foreach ([false, true] as $on) {
            $on ? app(LinkedInIntegration::class)->turnOn($this->user) : app(LinkedInIntegration::class)->turnOff($this->user);
            $this->start();
            $this->ended($this->take()->json('task.id'))->assertOk();
            $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill.result.outcome', 'filled'));
        }

        $this->assertDatabaseCount('linked_in_submissions', 0);
    }

    public function test_filling_in_a_form_never_means_it_was_sent(): void
    {
        $this->start();
        $this->ended($this->take()->json('task.id'))->assertOk();

        $this->show()->assertInertia(fn (Assert $page) => $page
            ->where('application.state', 'approved')
            ->where('form_fill.result', self::RESULT));
        $this->assertDatabaseMissing('application_events', ['to_state' => 'sent']);
        // The questions say where the person applies.
        $this->assertStringNotContainsString('Declaro', (string) DB::table('form_fills')->value('result'));

        $this->post(route('applications.status', $this->application), [
            'state' => 'sent', 'seen' => $this->application->refresh()->lastChangeId(), 'day' => '2027-01-15', 'sent_via' => 'website',
        ])->assertSessionHasNoErrors();
        $this->assertSame(ApplicationState::Sent, $this->application->refresh()->state);
        $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill', null));
    }

    public function test_a_helper_that_wants_to_submit_is_refused(): void
    {
        $this->start();
        $task = $this->take()->json('task.id');

        $this->callApi("tasks/{$task}/submission", ['attempt' => 1])->assertConflict();
        $this->assertStopped($task, HelperTaskState::Failed, 'never_submits');
        $this->assertNull(HelperTask::query()->findOrFail($task)->submission_started_at);
        $this->assertSame(ApplicationState::Approved, $this->application->refresh()->state);
    }

    public function test_a_form_that_could_not_be_filled_in_can_be_tried_again(): void
    {
        $this->start();
        $task = $this->take()->json('task.id');
        $this->callApi("tasks/{$task}/stop", ['attempt' => 1, 'state' => 'waiting_for_user', 'error_code' => 'browser_closed'])->assertOk();
        $this->show()->assertInertia(fn (Assert $page) => $page
            ->where('form_fill.task.state', 'waiting_for_user')
            ->where('form_fill.task.error_code', 'browser_closed'));
        $this->get(route('applications.kit', $this->application))->assertOk();
        // The list of tasks does not repeat it with what may be old.
        $this->post(route('helper-tasks.retry', $task));
        $this->assertSame(HelperTaskState::WaitingForUser, HelperTask::query()->findOrFail($task)->state);

        $this->start();
        $this->assertSame(HelperTaskState::Cancelled, HelperTask::query()->findOrFail($task)->state);
        $this->ended($this->take()->json('task.id'), ['outcome' => 'form_not_found', 'files' => [], 'filled' => [], 'left' => []])->assertOk();
        $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill.result.outcome', 'form_not_found'));
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('invalidResults')]
    public function test_a_result_that_does_not_fit_is_refused(array $change): void
    {
        $this->start();
        $task = $this->take()->json('task.id');

        $this->ended($task, $change)->assertUnprocessable();
        $this->assertStopped($task, HelperTaskState::Failed, 'invalid_result');
        $this->assertNull(FormFill::query()->sole()->result);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidResults(): array
    {
        return [
            'says it was sent' => [['outcome' => 'sent']],
            'says what was written' => [['filled' => [['question' => 'Email', 'source' => 'profile', 'values' => ['ana@example.com']]]]],
            'another service' => [['service' => 'workday']],
        ];
    }

    public function test_the_person_can_cancel_it(): void
    {
        $this->start();
        $task = $this->take()->json('task.id');
        $this->cancel()->assertRedirect();

        // So the helper closes the window.
        $this->ended($task)->assertConflict();
        $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill', ['task' => null, 'result' => null]));
    }

    public function test_what_is_no_longer_approved_stops(): void
    {
        $this->start();
        $task = $this->take()->json('task.id');
        $this->delete(route('applications.reopen', $this->application));

        $this->ended($task)->assertConflict();
        $this->assertStopped($task, HelperTaskState::Cancelled, 'approval_changed');
    }

    public function test_the_result_of_an_older_version_is_not_shown(): void
    {
        $this->start();
        $this->ended($this->take()->json('task.id'))->assertOk();
        $this->again($this->application);
        $this->finish($this->answer('Programadora de PHP.'))->assertOk();
        $this->approve(2);

        $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill', ['task' => null, 'result' => null]));
    }

    public function test_another_link_drops_what_the_helper_had(): void
    {
        $this->start();
        $task = $this->take()->json('task.id');
        $this->put(route('applications.kit-link', $this->application), ['url' => 'https://outra.example/form'])->assertSessionHasNoErrors();

        $this->assertSame(HelperTaskState::Cancelled, HelperTask::query()->findOrFail($task)->state);
        $this->start();
        $this->assertSame('https://outra.example/form', $this->take()->json('task.input.url'));
    }

    public function test_nobody_else_can_read_or_start_it(): void
    {
        $this->start();
        $task = $this->take()->json('task.id');
        $this->ended($task)->assertOk();

        $this->actingAs($this->other);
        app(CurrentUser::class)->run($this->other, function () use ($task): void {
            [, $this->token] = Helper::link('Outro computador');
            $this->assertSame(0, FormFill::query()->count());
            $this->assertSame(0, CareerProfile::current()->facts()->count());
            $this->ended($task)->assertNotFound();
        });
        $this->show()->assertNotFound();
        $this->start()->assertNotFound();
        $this->cancel()->assertNotFound();

        $this->actingAs($this->user);
        $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill.result.outcome', 'filled'));
        $this->assertSame(1, $this->fills());
    }

    private function approve(int $version = 1): void
    {
        $this->post(route('applications.approve', $this->application), ['version' => $version]);
        $this->assertSame(ApplicationState::Approved, $this->application->refresh()->state);
    }

    private function show(): TestResponse
    {
        return $this->get(route('applications.show', $this->application));
    }

    private function start(): TestResponse
    {
        return $this->post(route('form-fills.store', $this->application));
    }

    private function cancel(): TestResponse
    {
        return $this->delete(route('form-fills.destroy', $this->application));
    }

    /** The helper asks for work in the browser. */
    private function take(): TestResponse
    {
        return $this->callApi('tasks/next', ['capabilities' => ['browser'], 'versions' => ['fill_form' => [1]]])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function ended(string $task, array $change = []): TestResponse
    {
        return $this->callApi("tasks/{$task}/result", ['attempt' => 1, 'result' => [...self::RESULT, ...$change]]);
    }

    private function fills(): int
    {
        return HelperTask::query()->where('type', 'fill_form')->count();
    }

    private function assertOffered(bool $offered): void
    {
        $this->show()->assertInertia(fn (Assert $page) => $page->where('form_fill', $offered ? ['task' => null, 'result' => null] : null));

        if (! $offered) {
            $this->start();
            $this->assertSame(0, $this->fills());
        }
    }

    private function assertStopped(string $task, HelperTaskState $state, string $code): void
    {
        $stopped = HelperTask::query()->findOrFail($task);
        $this->assertSame([$state, $code], [$stopped->state, $stopped->error_code]);
        $this->assertFalse($stopped->mayHaveSubmitted());
    }
}
