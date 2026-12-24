<?php

namespace Tests\Feature;

use App\Actions\TrackApplication;
use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Enums\FormQuestionKind;
use App\Enums\HelperTaskState;
use App\Enums\LinkedInEvent;
use App\Models\Application;
use App\Models\ApplicationEvent;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;
use App\Models\LinkedInSubmission;
use App\Models\SavedAnswer;
use App\Support\CurrentUser;
use App\Support\LinkedInIntegration;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApplicationTestCase;

class LinkedInSubmissionTest extends ApplicationTestCase
{
    private const array FORM = ['files' => ['cv'], 'fields' => [
        ['question' => 'Email', 'kind' => 'text', 'values' => ['ana@example.com'], 'source' => 'profile'],
        ['question' => 'Seguir Exemplo Lda', 'kind' => 'agreement', 'values' => [], 'source' => 'blank'],
    ]];

    private const array QUESTION = [
        'question' => 'Anos de experiência com PHP?', 'kind' => 'number', 'options' => [], 'required' => true,
        'max_length' => null, 'suggestion' => [], 'refused' => false,
    ];

    private const array DECLARATION = [
        ...self::QUESTION, 'question' => 'Declaro que é verdade', 'kind' => 'agreement',
    ];

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->job->forceFill(['source' => 'linkedin', 'external_id' => '4100000001', 'easy_apply' => true])->save();
        $this->application = $this->ask();
        $this->finish($this->answer())->assertOk();
        $this->approve();
        app(LinkedInIntegration::class)->turnOn($this->user);
        LinkedInAccount::current()->checked($this->helperId());
    }

    public function test_it_is_offered_only_for_an_approved_easy_apply_job_while_connected(): void
    {
        $this->assertOffered(true);

        foreach ([['easy_apply' => false], ['easy_apply' => null], ['source' => 'text'], ['external_id' => '../1']] as $job) {
            $before = $this->job->only(array_keys($job));
            $this->job->forceFill($job)->save();
            $this->assertOffered(false);
            $this->job->forceFill($before)->save();
        }

        LinkedInAccount::current()->checked(null);
        $this->assertOffered(false);
        LinkedInAccount::current()->checked($this->helperId());

        $this->delete(route('applications.reopen', $this->application));
        $this->assertOffered(false);
        $this->approve();
        $this->assertOffered(true);

        app(LinkedInIntegration::class)->turnOff($this->user);
        $this->show()->assertInertia(fn (Assert $page) => $page->where('linkedin', null));
        $this->start()->assertNotFound();
        $this->assertSame(0, $this->visits());
    }

    public function test_the_helper_gets_the_approved_files_and_only_confirmed_facts(): void
    {
        $this->start()->assertRedirect(route('applications.show', $this->application));
        // A second click changes nothing.
        $this->start();
        $this->assertSame(1, $this->visits());

        $input = $this->visit()->json('task.input');
        $this->assertSame('4100000001', $input['job_id']);
        $this->assertFalse($input['submit']);
        $this->assertStringStartsWith('%PDF', (string) base64_decode($input['files']['cv']['content'], true));
        $this->assertStringStartsWith('%PDF', (string) base64_decode($input['files']['letter']['content'], true));
        $this->assertSame('ana@example.com', $input['contact']['email']);
        $this->assertSame([['label' => 'Portefólio', 'url' => 'https://example.com/ana']], $input['links']);
        $this->assertSame(
            ['salary_amount' => 42000, 'salary_period' => 'year', 'notice_period_days' => null, 'right_to_work_eu' => null],
            $input['preferences'],
        );
        $this->assertSame([[], []], [$input['answers'], $input['saved_answers']]);
    }

    public function test_the_person_confirms_the_form_before_it_is_sent(): void
    {
        $this->fillIn();
        $this->assertSame(ApplicationState::Approved, $this->application->refresh()->state);
        $this->show()->assertInertia(fn (Assert $page) => $page
            ->where('linkedin.outcome', 'review')
            ->where('linkedin.form', self::FORM)
            ->where('linkedin.limit', ['per_day' => LinkedInAccount::current()->applications_per_day, 'used' => 0])
            ->where('form_sending', null)
            ->where('submitted_form', null));

        $this->confirm(str_repeat('0', 64));
        $this->assertSame(1, $this->visits());
        $this->confirm();
        $this->confirm();
        $this->assertSame(2, $this->visits());

        $task = $this->visit()->assertJsonPath('task.input.submit', true)->json('task.id');
        $this->part($task)->assertOk();
        $this->submission($task)->assertOk();
        $this->show()->assertInertia(fn (Assert $page) => $page->where('application.state', 'sending')->where('form_sending', 'now'));
        // The first yes may not have arrived.
        $this->submission($task)->assertOk();
        $this->assertSame(1, $this->used());

        $this->travel(5)->seconds();
        $this->ended($task, 'sent')->assertOk();
        $this->ended($task, 'sent')->assertOk();

        $event = $this->application->refresh()->events->last();
        $this->assertSame(
            ['sent', 'linkedin', 'linkedin'],
            [$this->application->state->value, $event?->source->value, $event?->sent_via?->value],
        );
        $this->assertSame(1, ApplicationEvent::query()->where('to_state', 'sent')->count());
        $this->show()->assertInertia(fn (Assert $page) => $page
            ->where('linkedin', null)
            ->where('submitted_form.form', self::FORM)
            ->where('submitted_form.version', 1)
            ->where('submitted_form.at', now()->toJSON()));

        $this->start();
        $this->assertSame(2, $this->visits());
    }

    public function test_the_person_may_choose_to_send_without_confirming(): void
    {
        $this->put(route('linkedin.review'), ['send_without_review' => 'talvez'])->assertSessionHasErrors('send_without_review');
        $this->put(route('linkedin.review'), ['send_without_review' => true])->assertSessionHasNoErrors();
        $this->start();
        $task = $this->visit()->assertJsonPath('task.input.submit', true)->json('task.id');

        // Without the form, the web app cannot say what is being sent.
        $this->submission($task)->assertConflict();
        $this->assertStopped($task, 'form_changed');

        $this->travel(61)->seconds();
        $this->start();
        $task = $this->visit()->json('task.id');
        $this->part($task);
        $this->submission($task)->assertOk();
        $this->ended($task, 'sent')->assertOk();
        $this->assertSame(ApplicationState::Sent, $this->application->refresh()->state);
    }

    public function test_a_question_waits_for_the_person_and_the_answer_is_kept_if_they_agree(): void
    {
        $task = $this->question(self::QUESTION, self::DECLARATION);
        $this->show()->assertInertia(fn (Assert $page) => $page
            ->where('linkedin.outcome', 'questions')
            ->where('linkedin.questions', [self::QUESTION, self::DECLARATION]));

        $yes = ['values' => ['yes'], 'save' => true];

        foreach ([[], ['muitos'], ['1', '2']] as $values) {
            $this->reply($task, [['values' => $values, 'save' => true], $yes])->assertSessionHasErrors();
        }
        $this->reply($task, [['values' => ['5'], 'save' => true], ['values' => ['não'], 'save' => false]])->assertSessionHasErrors('answers.1.values.0');
        $this->reply('outra', [['values' => ['5'], 'save' => true], $yes]);
        $this->assertSame(1, $this->visits());

        $this->reply($task, [['values' => ['5'], 'save' => true], $yes])->assertSessionHasNoErrors();
        $answers = [
            ['question' => self::QUESTION['question'], 'kind' => 'number', 'values' => ['5']],
            ['question' => self::DECLARATION['question'], 'kind' => 'agreement', 'values' => ['yes']],
        ];
        // What one declares is never kept.
        $this->visit()->assertJsonPath('task.input.answers', $answers)->assertJsonPath('task.input.saved_answers', [$answers[0]]);

        $stored = json_encode([DB::table('saved_answers')->get(), DB::table('linked_in_submissions')->get()]);
        $this->assertStringNotContainsString('experi', (string) $stored);
    }

    public function test_an_answer_is_not_kept_without_agreeing_and_a_kept_one_can_be_changed_and_deleted(): void
    {
        $task = $this->question(self::QUESTION);
        $this->reply($task, [['values' => ['5'], 'save' => false]])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('saved_answers', 0);

        SavedAnswer::remember('Anos de experiência com PHP?', FormQuestionKind::Number, ['5']);
        SavedAnswer::remember('anos de  experiencia com PHP *', FormQuestionKind::Number, ['6']);
        $answer = SavedAnswer::query()->sole();

        $this->get(route('saved-answers.index'))->assertInertia(fn (Assert $page) => $page
            ->component('answers/Index')->has('answers', 1)->where('answers.0.values', ['6']));

        $this->actingAs($this->other)->get(route('saved-answers.index'))->assertInertia(fn (Assert $page) => $page->has('answers', 0));
        $this->delete(route('saved-answers.destroy', $answer->id))->assertNotFound();
        $this->assertDatabaseCount('saved_answers', 1);

        // They stay reachable with the integration off.
        app(LinkedInIntegration::class)->turnOff($this->user);
        $this->actingAs($this->user)->delete(route('saved-answers.destroy', $answer->id))->assertRedirect(route('saved-answers.index'));
        $this->assertDatabaseCount('saved_answers', 0);
    }

    /**
     * @return array<string, array{Closure(self): mixed, string}>
     */
    public static function lastMoment(): array
    {
        return [
            'another version of the CV' => [function (self $test): void {
                $draft = $test->application->drafts()->sole();
                $content = $draft->content;
                $content['cv']['summary'][0]['text'] = 'Outro resumo.';
                $draft->forceFill(['content' => $content])->saveQuietly();
            }, 'approval_changed'],
            'back in review' => [fn (self $test) => $test->delete(route('applications.reopen', $test->application)), 'approval_changed'],
            'given up' => [fn (self $test) => $test->post(route('applications.status', $test->application), [
                'state' => 'withdrawn', 'seen' => $test->application->refresh()->lastChangeId(), 'day' => '2027-01-15',
            ]), 'approval_changed'],
            'the switch is off' => [fn (self $test) => app(LinkedInIntegration::class)->turnOff($test->user), 'not_allowed'],
            'the limit was reached' => [fn () => LinkedInAccount::current()->forceFill([
                'usage_day' => LinkedInAccount::today(), 'applications_used' => 15,
            ])->save(), 'limit_reached'],
            'LinkedIn is paused' => [fn () => LinkedInAccount::current()->forceFill([
                'paused_at' => now(), 'pause_reason' => LinkedInEvent::Captcha,
            ])->save(), 'limit_reached'],
            'the form is another' => [function (self $test): void {
                $form = self::FORM;
                $form['fields'][0]['values'] = ['outro@example.com'];
                $test->part($test->application->refresh()->linkedInSubmission->helper_task_id ?? '', $form);
            }, 'form_changed'],
        ];
    }

    /**
     * @param  Closure(self): mixed  $change
     */
    #[DataProvider('lastMoment')]
    public function test_nothing_is_submitted_when_something_changed_before_the_final_click(Closure $change, string $code): void
    {
        $this->fillIn();
        $this->confirm();
        $task = $this->visit()->json('task.id');
        $this->part($task)->assertOk();
        $used = $this->used();

        $this->as(fn () => $change($this));
        $this->submission($task)->assertConflict();

        $this->assertStopped($task, $code);
        $this->assertNotContains($this->application->refresh()->state, [ApplicationState::Sending, ApplicationState::Sent]);
        $this->assertNull($this->application->linkedInSubmission?->permitted_at);
        $this->assertContains($this->used(), [$used, 15]);
        $this->ended($task, 'sent')->assertConflict();
    }

    public function test_a_new_version_needs_the_form_to_be_confirmed_again(): void
    {
        $this->fillIn();
        $this->confirm();
        $this->visit();
        $this->post(route('applications.edit', $this->application), []);
        $this->delete(route('applications.reopen', $this->application));
        $this->again($this->application);
        $this->finish($this->answer('Programadora.'))->assertOk();
        $this->approve(2);

        $this->travel(2)->minutes();
        $this->start();
        $task = $this->visit()->json('task.id');
        $this->part($task);
        $this->submission($task)->assertConflict();
        $this->assertStopped($task, 'form_changed');
    }

    public function test_when_nobody_knows_whether_it_was_sent_only_the_person_decides(): void
    {
        $task = $this->permitted();
        $this->travel(3)->minutes();
        $this->visit()->assertExactJson(['task' => null]);
        $this->assertSame('may_have_submitted', $this->task($task)->error_code);
        $this->ended($task, 'sent')->assertConflict();

        $this->show()->assertInertia(fn (Assert $page) => $page
            ->where('form_sending', 'unknown')->where('linkedin', null)->where('submitted_form.form', self::FORM));
        $this->start();
        $this->confirm(str_repeat('0', 64));
        $this->post(route('helper-tasks.retry', $task), ['confirmed' => true]);
        $this->assertSame(2, $this->visits());
        $this->assertSame(HelperTaskState::WaitingForUser, $this->task($task)->state);

        // It works with the integration off too.
        app(LinkedInIntegration::class)->turnOff($this->user);
        $permitted = $this->application->refresh()->linkedInSubmission?->permitted_at;
        $this->settle('talvez')->assertSessionHasErrors('sent');
        $this->settle(true)->assertSessionHasNoErrors();
        $event = $this->application->refresh()->events->last();
        $this->assertSame(
            ['sent', 'user', 'linkedin', $permitted?->toJSON()],
            [$this->application->state->value, $event?->source->value, $event?->sent_via?->value, $event?->occurred_at->toJSON()],
        );
        $this->assertSame(HelperTaskState::Cancelled, $this->task($task)->state);
        $this->settle(false)->assertSessionHasErrors();
        $this->assertSame(ApplicationState::Sent, $this->application->refresh()->state);
    }

    public function test_it_can_be_sent_again_only_after_the_person_says_it_was_not_sent(): void
    {
        $task = $this->permitted();
        $this->settle(false)->assertSessionHasErrors();
        $this->callApi('linkedin/report', ['event' => 'unconfirmed'])->assertExactJson(['paused' => true]);
        $this->callApi("tasks/{$task}/stop", ['attempt' => 1, 'state' => 'waiting_for_user', 'error_code' => 'linkedin_unconfirmed'])
            ->assertOk()->assertJsonPath('state', 'waiting_for_user');

        // Resuming the work on LinkedIn does not repeat it.
        $this->post(route('linkedin.resume'));
        $this->travel(2)->minutes();
        $this->start();
        $this->visit()->assertExactJson(['task' => null]);
        $this->assertSame(ApplicationState::Sending, $this->application->refresh()->state);

        $this->settle(false)->assertSessionHasNoErrors();
        $this->assertSame(ApplicationState::Approved, $this->application->refresh()->state);
        $this->show()->assertInertia(fn (Assert $page) => $page
            ->where('linkedin.available', true)->where('linkedin.visit', null)->where('linkedin.form', null)->where('submitted_form', null));

        // The earlier confirmation is not used again.
        $this->travel(2)->minutes();
        $this->start();
        $this->visit()->assertJsonPath('task.input.submit', false);
    }

    public function test_what_goes_by_email_stops_the_form_and_is_not_settled_here(): void
    {
        $this->fillIn();
        $this->confirm();
        $task = $this->visit()->json('task.id');
        $this->part($task);
        app(TrackApplication::class)->startSending($this->application, ApplicationEventSource::Gmail);

        $this->submission($task)->assertConflict();
        $this->assertStopped($task, 'approval_changed');
        $this->show()->assertInertia(fn (Assert $page) => $page->where('application.state', 'sending')->where('form_sending', null)->where('linkedin', null));

        foreach ([true, false] as $sent) {
            $this->settle($sent)->assertSessionHasErrors('state');
        }
        $this->assertSame(ApplicationState::Sending, $this->application->refresh()->state);
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function wrongResults(): array
    {
        return [
            'sent without permission' => ['sent', false, true],
            'review after the permission' => ['review', true, true],
            'review without a form' => ['review', false, false],
            'questions without any' => ['questions', false, true],
        ];
    }

    #[DataProvider('wrongResults')]
    public function test_a_result_that_does_not_fit_changes_nothing(string $outcome, bool $permitted, bool $withForm): void
    {
        if ($permitted) {
            $task = $this->permitted();
        } else {
            $this->start();
            $task = $this->visit()->json('task.id');

            if ($withForm) {
                $this->part($task);
            }
        }

        $this->ended($task, $outcome)->assertUnprocessable();
        $this->assertSame($permitted ? ApplicationState::Sending : ApplicationState::Approved, $this->application->refresh()->state);
        $this->assertNull($this->application->linkedInSubmission?->outcome);
    }

    public function test_a_visit_that_ends_without_a_form_says_why_and_can_be_tried_again(): void
    {
        foreach (['job_closed', 'already_applied', 'no_easy_apply', 'unsupported_form'] as $outcome) {
            $this->start();
            $this->ended($this->visit()->json('task.id'), $outcome)->assertOk();
            $this->show()->assertInertia(fn (Assert $page) => $page->where('linkedin.outcome', $outcome)->where('linkedin.available', true));
            $this->assertSame(ApplicationState::Approved, $this->application->refresh()->state);
            $this->travel(2)->minutes();
        }
        $this->assertSame(0, $this->used());
    }

    public function test_the_person_can_stop_it_until_something_may_have_been_submitted(): void
    {
        $this->start();
        $task = $this->visit()->json('task.id');
        $this->cancel();
        $this->part($task)->assertConflict();
        $this->submission($task)->assertConflict();
        $this->show()->assertInertia(fn (Assert $page) => $page->where('linkedin.visit', null)->where('linkedin.outcome', null));

        $this->travel(2)->minutes();
        $task = $this->permitted();
        $this->cancel();
        $this->assertSame(ApplicationState::Sending, $this->application->refresh()->state);
        $this->assertNotNull($this->application->linkedInSubmission?->permitted_at);
        $this->ended($task, 'sent')->assertOk();
        $this->assertSame(ApplicationState::Sent, $this->application->refresh()->state);
    }

    public function test_answers_stay_after_stopping_a_visit_and_go_when_the_filled_form_is_discarded(): void
    {
        $this->reply($this->question(self::QUESTION), [['values' => ['50'], 'save' => false]]);
        $this->cancel();
        $this->assertCount(1, $this->application->refresh()->linkedInSubmission->answers ?? []);

        $this->start();
        $task = $this->visit()->assertJsonPath('task.input.answers.0.values', ['50'])->json('task.id');
        $this->part($task);
        $this->ended($task, 'review')->assertOk();
        $this->cancel();
        $this->show()->assertInertia(fn (Assert $page) => $page->where('linkedin.outcome', null)->where('linkedin.form', null));

        $this->travel(61)->seconds();
        $this->start();
        $this->visit()->assertJsonPath('task.input.answers', []);
    }

    public function test_another_person_sees_and_changes_nothing(): void
    {
        $task = $this->question(self::QUESTION);
        $before = DB::table('linked_in_submissions')->get();
        $this->actingAs($this->other);

        $this->show()->assertNotFound();
        $this->start()->assertNotFound();
        $this->reply($task, [['values' => ['5'], 'save' => true]])->assertNotFound();
        $this->confirm(str_repeat('0', 64))->assertNotFound();
        $this->cancel()->assertNotFound();
        $this->settle(true)->assertNotFound();
        $this->assertSame(0, LinkedInSubmission::query()->count());

        $this->assertEquals($before, DB::table('linked_in_submissions')->get());
        $this->assertDatabaseCount('helper_tasks', 2);
        $this->assertDatabaseCount('saved_answers', 0);

        // The choice to send without confirming is of each one.
        $this->put(route('linkedin.review'), ['send_without_review' => true]);
        $this->actingAs($this->user);
        $this->assertFalse(LinkedInAccount::current()->send_without_review);
    }

    private function approve(int $version = 1): void
    {
        $this->post(route('applications.approve', $this->application), ['version' => $version]);
        $this->assertSame(ApplicationState::Approved, $this->application->refresh()->state);
    }

    private function helperId(): int
    {
        return (int) DB::table('helpers')->where('user_id', $this->user->id)->value('id');
    }

    /** The first visit, which ends with the form for the person to read. */
    private function fillIn(): void
    {
        $this->start();
        $task = $this->visit()->json('task.id');
        $this->part($task)->assertOk();
        $this->ended($task, 'review')->assertOk();
        $this->travel(61)->seconds();
    }

    /** Everything up to the final click. */
    private function permitted(): string
    {
        $this->fillIn();
        $this->confirm();
        $task = $this->visit()->json('task.id');
        $this->part($task)->assertOk();
        $this->submission($task)->assertOk();
        $this->assertSame(ApplicationState::Sending, $this->application->refresh()->state);

        return $task;
    }

    /**
     * @param  array<string, mixed>  ...$questions
     */
    private function question(array ...$questions): string
    {
        $this->start();
        $task = $this->visit()->json('task.id');
        $this->ended($task, 'questions', array_values($questions))->assertOk();
        $this->travel(61)->seconds();

        return $task;
    }

    private function show(): TestResponse
    {
        return $this->get(route('applications.show', $this->application));
    }

    private function start(): TestResponse
    {
        return $this->post(route('linkedin-submissions.store', $this->application));
    }

    private function confirm(?string $hash = null): TestResponse
    {
        return $this->post(route('linkedin-submissions.confirm', $this->application), [
            'form_hash' => $hash ?? $this->application->refresh()->linkedInSubmission?->formHash(),
        ]);
    }

    private function cancel(): TestResponse
    {
        return $this->delete(route('linkedin-submissions.destroy', $this->application));
    }

    private function settle(bool|string $sent): TestResponse
    {
        return $this->post(route('applications.form-outcome', $this->application), ['sent' => $sent]);
    }

    /**
     * @param  list<array{values: list<string>, save: bool}>  $answers
     */
    private function reply(string $visit, array $answers): TestResponse
    {
        return $this->post(route('linkedin-submissions.answer', $this->application), ['visit' => $visit, 'answers' => $answers]);
    }

    /** The helper asks for work in the browser. */
    private function visit(): TestResponse
    {
        return $this->callApi('tasks/next', ['capabilities' => ['browser'], 'versions' => ['linkedin_apply' => [1]]])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function part(string $task, array $form = self::FORM): TestResponse
    {
        return $this->callApi("tasks/{$task}/part", ['attempt' => 1, 'part' => $form]);
    }

    private function submission(string $task): TestResponse
    {
        return $this->callApi("tasks/{$task}/submission", ['attempt' => 1]);
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     */
    private function ended(string $task, string $outcome, array $questions = []): TestResponse
    {
        return $this->callApi("tasks/{$task}/result", ['attempt' => 1, 'result' => ['outcome' => $outcome, 'questions' => $questions]]);
    }

    private function task(string $id): HelperTask
    {
        return HelperTask::query()->findOrFail($id);
    }

    private function visits(): int
    {
        return HelperTask::query()->where('type', 'linkedin_apply')->count();
    }

    private function used(): int
    {
        return (int) LinkedInAccount::query()->sole()->applications_used;
    }

    private function assertOffered(bool $offered): void
    {
        $this->show()->assertInertia(fn (Assert $page) => $offered
            ? $page->where('linkedin.available', true)
            : $page->where('linkedin', null));

        if (! $offered) {
            $this->start();
            $this->assertSame(0, $this->visits());
        }
    }

    private function assertStopped(string $task, string $code): void
    {
        $this->assertSame($code, $this->task($task)->error_code);
        $this->assertFalse($this->task($task)->mayHaveSubmitted());
        $this->assertTrue($this->task($task)->state->isFinished());
    }

    private function as(Closure $callback): mixed
    {
        return app(CurrentUser::class)->run($this->user, $callback);
    }
}
