<?php

namespace Tests\Feature;

use App\Actions\ApplicationApprovals;
use App\Actions\TrackApplication;
use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Exceptions\ApplicationRefused;
use App\Models\Application;
use App\Models\ApplicationEvent;
use App\Models\HelperTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\ApplicationTestCase;

class ApplicationStatusTest extends ApplicationTestCase
{
    public function test_an_application_goes_through_every_status_and_each_change_is_kept(): void
    {
        $application = $this->approved();
        $this->change($application, 'sent', ['day' => '2027-01-13', 'sent_via' => 'email', 'note' => 'Para a Rita.'])->assertSessionHasNoErrors();
        $this->change($application, 'replied', ['day' => '2027-01-14'])->assertSessionHasNoErrors();
        $this->change($application, 'interview', ['interview_at' => '2027-07-20T10:30'])->assertSessionHasNoErrors();
        // A second one.
        $this->change($application, 'interview', ['interview_at' => '2027-07-27T10:30'])->assertSessionHasNoErrors();
        $this->change($application, 'offer')->assertSessionHasNoErrors();
        $this->change($application, 'rejected')->assertSessionHasNoErrors();
        $this->change($application, 'withdrawn')->assertSessionHasNoErrors();

        $events = ApplicationEvent::query()->orderBy('id')->get();
        $this->assertSame(
            ['draft', 'in_review', 'approved', 'sent', 'replied', 'interview', 'interview', 'offer', 'rejected', 'withdrawn'],
            $events->map(fn (ApplicationEvent $event) => $event->to_state->value)->all(),
        );
        $this->assertSame(
            [null, 'draft', 'in_review', 'approved', 'sent', 'replied', 'interview', 'interview', 'offer', 'rejected'],
            $events->map(fn (ApplicationEvent $event) => $event->from_state?->value)->all(),
        );
        $this->assertSame(['user', 'helper', 'user'], $events->take(3)->map(fn (ApplicationEvent $event) => $event->source->value)->all());

        // When it happened is not when it was recorded.
        $this->assertSame(['2027-01-13 12:00:00', '2027-01-15 12:00:00'], [$events[3]->occurred_at->toDateTimeString(), $events[3]->recorded_at->toDateTimeString()]);
        $this->assertSame(['email', 'Para a Rita.'], [$events[3]->sent_via?->value, $events[3]->note]);
        $this->assertSame('2027-01-14 12:00:00', $events[4]->occurred_at->toDateTimeString());
        // Typed in Lisbon, in summer time.
        $this->assertSame('2027-07-20 09:30:00', $events[5]->interview_at?->toDateTimeString());

        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('application.state', 'withdrawn')
            ->where('application.editable', false)
            ->has('history.events', 10)
            ->where('history.events.0.to_state', 'withdrawn')
            ->where('history.events.5.occurred_at', '2027-01-14T12:00:00.000000Z')
            ->where('history.events.5.recorded_at', '2027-01-15T12:00:00.000000Z'));
    }

    public function test_sending_needs_an_approved_version_a_day_and_a_way(): void
    {
        $application = $this->written();
        $sent = ['day' => '2027-01-15', 'sent_via' => 'website'];

        $this->change($application, 'sent', $sent)->assertSessionHasErrors(['state' => 'Só uma versão aprovada pode ser marcada como enviada. Aprove-a primeiro.']);
        $this->assertSame(ApplicationState::InReview, $application->refresh()->state);

        $this->approve($application);
        $this->change($application, 'sent', ['sent_via' => null])->assertSessionHasErrors('sent_via');
        $this->change($application, 'sent', ['sent_via' => 'pombo'])->assertSessionHasErrors('sent_via');
        foreach ([null, '15/01/2027', '2027-01-16', '0202-01-15'] as $day) {
            $this->change($application, 'sent', ['day' => $day, 'sent_via' => 'email'])->assertSessionHasErrors('day');
        }

        // Changed behind the approval.
        $draft = $application->drafts()->sole();
        $content = $draft->content;
        $draft->update(['content' => [...$content, 'missing_requirements' => []]]);
        $this->change($application, 'sent', $sent)->assertSessionHasErrors('state');
        $draft->update(['content' => $content]);

        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
        $this->change($application, 'sent', $sent)->assertSessionHasNoErrors();
        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
    }

    public function test_the_last_day_is_today_in_lisbon(): void
    {
        $application = $this->approved();
        // Already the next day in Lisbon.
        $this->travelTo('2027-07-01 23:30:00');

        $this->change($application, 'sent', ['day' => '2027-07-02', 'sent_via' => 'email'])->assertSessionHasNoErrors();
        $this->assertSame('2027-07-01 23:30:00', $application->events()->get()->last()?->occurred_at->toDateTimeString());
    }

    public function test_states_of_the_text_and_answers_before_sending_cannot_be_chosen(): void
    {
        $application = $this->written();

        foreach (['draft', 'in_review', 'approved', 'sending', 'replied', 'interview', 'offer', 'rejected'] as $state) {
            $this->change($application, $state)->assertSessionHasErrors('state');
        }
        $this->change($application, 'inventado')->assertSessionHasErrors('state');

        $this->assertDatabaseCount('application_events', 2);
        $this->assertSame(ApplicationState::InReview, $application->refresh()->state);
    }

    public function test_an_answer_cannot_be_older_than_the_application(): void
    {
        $application = $this->sent();

        $this->change($application, 'replied', ['day' => '2027-01-12'])->assertSessionHasErrors('day');
        $this->change($application, 'replied', ['day' => '2027-01-13'])->assertSessionHasNoErrors();
    }

    public function test_a_mistake_is_corrected_and_stays_in_the_history(): void
    {
        $application = $this->sent();
        $this->change($application, 'rejected', ['note' => 'Engano']);
        $wrong = $application->events()->get()->last();

        $this->correct($application, 'interview', ['day' => '2027-01-14', 'interview_at' => '2027-01-20T10:00'])->assertSessionHasNoErrors();

        $application->refresh();
        $correction = $application->events->last();
        $this->assertSame(ApplicationState::Interview, $application->state);
        $this->assertSame(['correction', $wrong?->id, 'rejected'], [$correction?->kind->value, $correction?->corrects_id, $correction?->from_state?->value]);
        $this->assertSame('Engano', $wrong?->refresh()->note);
        $this->assertStanding($application, 'draft', 'in_review', 'approved', 'sent', 'interview');

        // It never happened at all.
        $this->correct($application, null)->assertSessionHasNoErrors();
        $this->assertStanding($application, 'draft', 'in_review', 'approved', 'sent');
        $this->assertSame(ApplicationState::Sent, $application->state);

        // The one before can be corrected now. Only its day changes.
        $this->correct($application, 'sent', ['day' => '2027-01-10', 'sent_via' => 'website'])->assertSessionHasNoErrors();
        $this->assertStanding($application, 'draft', 'in_review', 'approved', 'sent');
        $this->assertSame('2027-01-10 12:00:00', $application->standingEvents()[3]->occurred_at->toDateTimeString());

        // Not sent after all, so the texts can change again.
        $this->correct($application, null)->assertSessionHasNoErrors();
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
        $this->assertTrue($application->state->isEditable());
        $this->assertDatabaseCount('application_events', 9);

        // The approval is not undone here.
        $this->correct($application, null)->assertSessionHasErrors('state');
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('history.correction', null)
            ->has('history.events', 9)
            ->where('history.events.2.corrected', false)
            ->where('history.events.5.corrected', true));
    }

    public function test_a_correction_keeps_the_time_when_the_day_is_the_same(): void
    {
        $application = $this->approved();
        $this->change($application, 'sent', ['sent_via' => 'email']);
        $this->travel(2)->hours();

        $this->correct($application, 'sent', ['day' => '2027-01-15', 'sent_via' => 'other']);

        $event = $application->events()->get()->last();
        $this->assertSame(['other', '2027-01-15 12:00:00', '2027-01-15 14:00:00'], [
            $event?->sent_via?->value, $event?->occurred_at->toDateTimeString(), $event?->recorded_at->toDateTimeString(),
        ]);
    }

    public function test_a_page_that_is_out_of_date_changes_nothing(): void
    {
        $application = $this->sent();
        $seen = $application->refresh()->lastChangeId();
        $this->change($application, 'replied');

        $this->post(route('applications.status', $application), ['state' => 'offer', 'seen' => $seen, 'day' => '2027-01-15'])
            ->assertSessionHasErrors(['state' => 'O estado mudou entretanto. Confirme o estado atual e tente outra vez.']);
        $this->post(route('applications.correct', $application), ['state' => null, 'seen' => $seen])->assertSessionHasErrors('state');

        $this->assertSame(ApplicationState::Replied, $application->refresh()->state);
    }

    public function test_a_note_changes_nothing_else(): void
    {
        $application = $this->written();
        $this->post(route('applications.note', $application), ['note' => ' '])->assertSessionHasErrors('note');
        $this->post(route('applications.note', $application), ['note' => str_repeat('a', 2001)])->assertSessionHasErrors('note');
        $seen = $application->refresh()->lastChangeId();

        $this->post(route('applications.note', $application), ['note' => 'Falar com a Rita.'])->assertSessionHasNoErrors();

        $application->refresh();
        $this->assertSame([$seen, ApplicationState::InReview], [$application->lastChangeId(), $application->state]);
        $this->assertStanding($application, 'draft', 'in_review');
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('history.events.0.kind', 'note')
            ->where('history.events.0.note', 'Falar com a Rita.'));
    }

    public function test_giving_up_stops_the_ai_and_can_be_undone(): void
    {
        $application = $this->ask();

        $this->change($application, 'withdrawn')->assertSessionHasNoErrors();

        $this->assertSame('cancelled', HelperTask::query()->sole()->state->value);
        $this->again($application);
        $this->assertDatabaseCount('helper_tasks', 1);
        // It was never sent, so no answer can come.
        $this->change($application, 'replied')->assertSessionHasErrors('state');

        $this->correct($application, null)->assertSessionHasNoErrors();
        $this->again($application);
        $this->finish($this->answer())->assertOk();
        $this->assertSame(ApplicationState::InReview, $application->refresh()->state);
    }

    public function test_only_one_can_send_at_a_time(): void
    {
        $application = $this->approved();
        $tracking = app(TrackApplication::class);
        $stale = Application::query()->sole();

        $this->assertSame(1, $tracking->startSending($application, ApplicationEventSource::Gmail)->version);
        $this->assertRefused('sending', fn () => $tracking->startSending($stale, ApplicationEventSource::Helper));
        $this->change($application, 'sent', ['sent_via' => 'email'])->assertSessionHasErrors('state');
        $this->change($application, 'withdrawn')->assertSessionHasErrors('state');
        $this->delete(route('applications.reopen', $application));
        $this->assertSame(ApplicationState::Sending, $application->refresh()->state);

        $tracking->stopSending($application, ApplicationEventSource::Gmail);
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);

        $tracking->startSending($application, ApplicationEventSource::Gmail);
        $tracking->finishSending($application, ApplicationEventSource::Gmail, []);
        $this->assertRefused('not_allowed', fn () => $tracking->finishSending($application, ApplicationEventSource::Gmail, []));
        $this->assertSame(['sent', 'gmail'], [$application->refresh()->state->value, $application->events->last()?->source->value]);

        // The app knows that it was sent.
        $this->correct($application, null)->assertSessionHasErrors('state');
        $this->change($application, 'replied')->assertSessionHasNoErrors();
    }

    public function test_sending_needs_the_approval_at_that_moment(): void
    {
        $application = $this->written();

        $this->assertRefused('not_approved', fn () => app(TrackApplication::class)->startSending($application, ApplicationEventSource::Gmail));
        $this->assertSame(ApplicationState::InReview, $application->refresh()->state);
    }

    public function test_the_board_says_what_can_come_next(): void
    {
        $application = $this->sent();

        $this->get(route('applications.index'))->assertInertia(fn (Assert $page) => $page
            ->where('applications.0.state', 'sent')
            ->where('applications.0.since', '2027-01-13T12:00:00.000000Z')
            ->where('applications.0.next_states', ['replied', 'interview', 'offer', 'rejected', 'withdrawn'])
            ->where('applications.0.last_change', $application->refresh()->lastChangeId()));

        // It goes back to the board when it was changed there.
        $this->from(route('applications.index'))
            ->post(route('applications.status', $application), ['state' => 'offer', 'seen' => $application->lastChangeId(), 'day' => '2027-01-15'])
            ->assertRedirect(route('applications.index'));
    }

    public function test_another_person_sees_and_changes_nothing(): void
    {
        $application = $this->sent();
        $seen = $application->refresh()->lastChangeId();
        $this->actingAs($this->other);

        $this->get(route('applications.index'))->assertInertia(fn (Assert $page) => $page->has('applications', 0));
        $this->post(route('applications.status', $application), ['state' => 'offer', 'seen' => $seen, 'day' => '2027-01-15'])->assertNotFound();
        $this->post(route('applications.correct', $application), ['state' => null, 'seen' => $seen])->assertNotFound();
        $this->post(route('applications.note', $application), ['note' => 'Alheia'])->assertNotFound();
        $this->assertSame(0, ApplicationEvent::query()->count());

        $this->actingAs($this->user);
        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
        $this->assertDatabaseCount('application_events', 4);
    }

    public function test_events_are_never_changed_or_erased(): void
    {
        $this->sent();
        $event = ApplicationEvent::query()->orderByDesc('id')->firstOrFail();

        foreach ([fn () => $event->update(['note' => 'Outra']), fn () => $event->delete()] as $change) {
            try {
                $change();
                $this->fail('The history changed.');
            } catch (LogicException) {
                $this->assertNull($event->fresh()?->note);
            }
        }
    }

    public function test_only_the_status_service_writes_the_state(): void
    {
        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getFilename() !== 'ApplicationStatus.php') {
                $this->assertDoesNotMatchRegularExpression("/'state' => ApplicationState::(?!class|Draft->value)|ApplicationEvent::create|events\(\)->create/", $file->getContents(), $file->getFilename());
            }
        }

        // And it cannot be filled in with other data.
        $this->assertNotContains('state', (new Application)->getFillable());
    }

    public function test_applications_from_before_get_the_start_of_their_history(): void
    {
        $application = $this->written();
        $migration = require database_path('migrations/2026_12_24_120000_create_application_events_table.php');
        $migration->down();
        DB::table('applications')->update(['created_at' => '2027-01-02 09:00:00', 'updated_at' => '2027-01-03 09:00:00']);
        $migration->up();

        $application = $application->fresh();
        $this->assertStanding($application, 'draft', 'in_review');
        $this->assertSame(['2027-01-02', '2027-01-03'], $application?->events->map(fn (ApplicationEvent $event) => $event->occurred_at->toDateString())->all());
        $this->change($application, 'withdrawn')->assertSessionHasNoErrors();
    }

    private function written(): Application
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();

        return $application->refresh();
    }

    private function approved(): Application
    {
        $application = $this->written();
        $this->approve($application);
        $this->assertNotNull(app(ApplicationApprovals::class)->approvedDraft($application));

        return $application->refresh();
    }

    private function sent(): Application
    {
        $application = $this->approved();
        $this->change($application, 'sent', ['day' => '2027-01-13', 'sent_via' => 'email'])->assertSessionHasNoErrors();

        return $application->refresh();
    }

    private function approve(Application $application): void
    {
        $this->post(route('applications.approve', $application), ['version' => 1]);
    }

    /**
     * @param  array<string, string|null>  $data
     */
    private function change(Application $application, string $state, array $data = []): TestResponse
    {
        return $this->post(route('applications.status', $application), [
            'state' => $state, 'seen' => $application->refresh()->lastChangeId(), 'day' => '2027-01-15', ...$data,
        ]);
    }

    /**
     * @param  array<string, string|null>  $data
     */
    private function correct(Application $application, ?string $state, array $data = []): TestResponse
    {
        return $this->post(route('applications.correct', $application), [
            'state' => $state, 'seen' => $application->refresh()->lastChangeId(), 'day' => '2027-01-15', ...$data,
        ]);
    }

    private function assertStanding(?Application $application, string ...$states): void
    {
        $standing = $application?->refresh()->standingEvents() ?? [];
        $this->assertSame($states, array_map(fn (ApplicationEvent $event) => $event->to_state->value, $standing));
    }

    private function assertRefused(string $reason, \Closure $change): void
    {
        try {
            $change();
            $this->fail('It was accepted.');
        } catch (ApplicationRefused $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
