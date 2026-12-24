<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplicationReminder;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\ApplicationTestCase;

class FollowUpTest extends ApplicationTestCase
{
    public function test_an_application_without_an_answer_appears_after_ten_days_and_closing_is_suggested_after_thirty(): void
    {
        $application = $this->sent();

        // Sent on the 15th of January.
        $this->travelTo('2027-01-24 23:59:59');
        $this->assertDue();
        $this->travelTo('2027-01-25 00:00:00');
        $this->assertDue(['follow_up', 10]);
        $this->travelTo('2027-02-13 12:00:00');
        $this->assertDue(['follow_up', 29]);
        $this->travelTo('2027-02-14 12:00:00');
        $this->assertDue(['close', 30]);

        // It only suggests.
        $this->assertSame('sent', $application->refresh()->state->value);
        $this->assertDatabaseCount('application_events', 4);
        $this->assertDatabaseCount('application_reminders', 0);
    }

    public function test_days_are_those_of_lisbon_across_the_change_to_summer_time(): void
    {
        $this->approved();
        // The clock moves on the 28th. This is 23:30 on the 20th in Lisbon.
        $this->travelTo('2027-03-20 23:30:00');
        $this->markSent('2027-03-20');

        // 23:59 on the 29th, and then midnight.
        $this->travelTo('2027-03-29 22:59:00');
        $this->assertDue();
        $this->travelTo('2027-03-29 23:00:00');
        $this->assertDue(['follow_up', 10]);
        $this->travelTo('2027-04-18 22:59:00');
        $this->assertDue(['follow_up', 29]);
        $this->travelTo('2027-04-18 23:00:00');
        $this->assertDue(['close', 30]);
    }

    public function test_the_person_changes_the_number_of_days(): void
    {
        $this->sent();
        $this->travelTo('2027-01-18 12:00:00');
        $this->assertDue();

        foreach ([null, 0, 30, 2.5, 'dez'] as $days) {
            $this->patch(route('reminders.days'), ['days' => $days])->assertSessionHasErrors('days');
        }
        $this->patch(route('reminders.days'), ['days' => 3])->assertSessionHasNoErrors();

        $this->assertDue(['follow_up', 3]);
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('follow_up_days', 3)->where('has_applications', true));
        $this->actingAs($this->other)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('follow_up_days', 10)->where('has_applications', false)->has('follow_ups', 0));
    }

    public function test_an_answer_or_giving_up_ends_the_automatic_reminder_and_keeps_the_own_one(): void
    {
        $application = $this->sent();
        $this->add($application, '2027-01-25', 'Ligar à Rita.');
        $this->travelTo('2027-01-26 12:00:00');

        foreach (['replied', 'interview', 'offer', 'rejected', 'withdrawn'] as $state) {
            $this->assertDue(['own', null], ['follow_up', 11]);
            $this->change($application, $state)->assertSessionHasNoErrors();
            $this->assertDue(['own', null]);

            // It was a mistake, so it counts again.
            $this->post(route('applications.correct', $application), [
                'state' => null, 'seen' => $application->refresh()->lastChangeId(),
            ])->assertSessionHasNoErrors();
        }
    }

    public function test_an_automatic_reminder_is_postponed_done_and_dismissed(): void
    {
        $application = $this->sent();
        $this->travelTo('2027-01-25 12:00:00');

        foreach ([null, '2027-01-25', '2027-01-24', '26/01/2027', '2040-01-01'] as $day) {
            $this->decide($application, 'postponed', day: $day)->assertSessionHasErrors('day');
        }
        $this->decide($application, 'postponed', day: '2027-01-28')->assertSessionHasNoErrors();
        $this->travelTo('2027-01-27 12:00:00');
        $this->assertDue();
        $this->travelTo('2027-01-28 12:00:00');
        $this->assertDue(['follow_up', 13]);

        $this->decide($application, 'done');
        $this->assertDue();
        $this->travelTo('2027-02-13 12:00:00');
        $this->assertDue();

        // The suggestion to close is another one.
        $this->travelTo('2027-02-14 12:00:00');
        $this->assertDue(['close', 30]);
        $this->decide($application, 'postponed', 'close', '2027-02-20');
        $this->assertDue();
        $this->travelTo('2027-02-20 12:00:00');
        $this->assertDue(['close', 36]);
        $this->decide($application, 'dismissed', 'close');
        $this->travelTo('2027-12-01 12:00:00');
        $this->assertDue();

        $this->assertSame('sent', $application->refresh()->state->value);
        $this->assertDatabaseCount('application_reminders', 2);
    }

    public function test_postponing_past_the_thirtieth_day_also_holds_the_suggestion_to_close(): void
    {
        $application = $this->sent();
        $this->travelTo('2027-02-12 12:00:00');
        $this->decide($application, 'postponed', day: '2027-02-18');

        $this->travelTo('2027-02-15 12:00:00');
        $this->assertDue();
        $this->travelTo('2027-02-18 12:00:00');
        $this->assertDue(['close', 34]);
    }

    public function test_correcting_the_day_of_sending_moves_the_reminder_and_keeps_what_was_decided(): void
    {
        $application = $this->sent();
        $this->travelTo('2027-01-25 12:00:00');
        $this->correctSent($application, '2027-01-20');
        $this->assertDue();
        $this->correctSent($application, '2027-01-15');
        $this->assertDue(['follow_up', 10]);

        $this->decide($application, 'dismissed');
        $this->correctSent($application, '2027-01-14');
        $this->assertDue();
    }

    public function test_an_old_page_decides_nothing(): void
    {
        $application = $this->sent();
        $event = $this->sentEvent($application);
        $send = fn (string $kind) => $this->post(route('reminders.automatic', $application), ['kind' => $kind, 'event' => $event, 'choice' => 'done']);

        // Not yet.
        $send('follow_up')->assertRedirect();
        $this->travelTo('2027-02-14 12:00:00');
        // It is the other one now.
        $send('follow_up')->assertRedirect();
        $send('own')->assertSessionHasErrors('kind');
        $this->post(route('reminders.automatic', $application), ['kind' => 'close', 'event' => $event + 100, 'choice' => 'done']);
        $this->change($application, 'replied');
        $send('close')->assertRedirect();

        $this->assertDatabaseCount('application_reminders', 0);
    }

    public function test_the_person_sets_a_reminder_on_any_application(): void
    {
        $this->getReady();
        $this->prepare();
        $application = Application::query()->sole();

        foreach ([['2027-01-14', 'Ontem'], [null, 'Sem dia'], ['2027-01-20', ''], ['2027-01-20', str_repeat('a', 501)]] as [$day, $note]) {
            $this->add($application, $day, $note)->assertSessionHasErrors();
        }
        $this->add($application, '2027-01-20', 'Rever a carta.')->assertSessionHasNoErrors();
        $this->add($application, '2027-01-15', 'Hoje.')->assertSessionHasNoErrors();
        $this->assertDue(['own', null]);

        // Its page also shows those to come.
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->has('follow_ups', 2)
            ->where('follow_ups.0.note', 'Hoje.')
            ->where('follow_ups.1.note', 'Rever a carta.')
            ->where('follow_ups.1.remind_on', '2027-01-20'));

        [$later, $today] = ApplicationReminder::query()->orderBy('id')->get()->all();
        $this->patch(route('reminders.update', $today), ['choice' => 'postponed', 'day' => '2027-01-15'])->assertSessionHasErrors('day');
        $this->patch(route('reminders.update', $today), ['choice' => 'postponed', 'day' => '2027-01-22'])->assertSessionHasNoErrors();
        $this->assertDue();

        $this->travelTo('2027-01-22 12:00:00');
        $this->assertDue(['own', null], ['own', null]);
        $this->patch(route('reminders.update', $later), ['choice' => 'done']);
        $this->patch(route('reminders.update', $today), ['choice' => 'dismissed']);
        $this->assertDue();

        // Decided once.
        $this->patch(route('reminders.update', $later), ['choice' => 'postponed', 'day' => '2027-01-30']);
        $this->assertSame(['done', '2027-01-20'], [$later->refresh()->outcome?->value, $later->remind_on]);
    }

    public function test_interviews_of_the_next_seven_days_appear_by_time(): void
    {
        $application = $this->sent();
        // Seven days away, late in the day in Lisbon, and one day more.
        foreach (['2027-01-23T00:00', '2027-01-22T23:59', '2027-01-15T09:00', '2027-01-14T18:00', '2027-01-15T09:00'] as $time) {
            $this->change($application, 'interview', ['interview_at' => $time])->assertSessionHasNoErrors();
        }

        $times = fn () => array_column($this->due(), 'interview_at');
        $this->assertSame(['2027-01-15T09:00:00.000000Z', '2027-01-22T23:59:00.000000Z'], $times());

        // The last one was recorded wrongly.
        $this->post(route('applications.correct', $application), [
            'state' => 'interview', 'seen' => $application->refresh()->lastChangeId(), 'day' => '2027-01-15', 'interview_at' => '2027-01-18T10:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['2027-01-15T09:00:00.000000Z', '2027-01-18T10:00:00.000000Z', '2027-01-22T23:59:00.000000Z'], $times());

        $this->change($application, 'rejected')->assertSessionHasNoErrors();
        $this->assertSame([], $times());
    }

    public function test_another_person_sees_and_changes_nothing(): void
    {
        $application = $this->sent();
        $this->add($application, '2027-01-25', 'Meu.');
        $reminder = ApplicationReminder::query()->sole();
        $event = $this->sentEvent($application);
        $this->travelTo('2027-01-25 12:00:00');

        $this->actingAs($this->other);
        $this->assertDue();
        $this->add($application, '2027-01-30', 'Alheio.')->assertNotFound();
        $this->patch(route('reminders.update', $reminder), ['choice' => 'done'])->assertNotFound();
        $this->post(route('reminders.automatic', $application), ['kind' => 'follow_up', 'event' => $event, 'choice' => 'done'])->assertNotFound();

        $this->actingAs($this->user);
        $this->assertDue(['own', null], ['follow_up', 10]);
        $this->assertDatabaseCount('application_reminders', 1);
    }

    private function approved(): Application
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();
        $this->post(route('applications.approve', $application), ['version' => 1]);

        return $application->refresh();
    }

    private function sent(): Application
    {
        $this->approved();

        return $this->markSent('2027-01-15');
    }

    private function markSent(string $day): Application
    {
        $application = Application::query()->sole();
        $this->change($application, 'sent', ['day' => $day, 'sent_via' => 'email'])->assertSessionHasNoErrors();

        return $application->refresh();
    }

    private function correctSent(Application $application, string $day): void
    {
        $this->post(route('applications.correct', $application), [
            'state' => 'sent', 'seen' => $application->refresh()->lastChangeId(), 'day' => $day, 'sent_via' => 'email',
        ])->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, string>  $data
     */
    private function change(Application $application, string $state, array $data = []): TestResponse
    {
        return $this->post(route('applications.status', $application), [
            'state' => $state, 'seen' => $application->refresh()->lastChangeId(), 'day' => now('Europe/Lisbon')->toDateString(), ...$data,
        ]);
    }

    private function add(Application $application, ?string $day, string $note): TestResponse
    {
        return $this->post(route('reminders.store', $application), ['day' => $day, 'note' => $note]);
    }

    private function decide(Application $application, string $choice, string $kind = 'follow_up', ?string $day = null): TestResponse
    {
        return $this->post(route('reminders.automatic', $application), [
            'kind' => $kind, 'event' => $this->sentEvent($application), 'choice' => $choice, 'day' => $day,
        ]);
    }

    /** The first time it was sent, whatever was corrected. */
    private function sentEvent(Application $application): int
    {
        return (int) $application->events()->where('to_state', 'sent')->min('id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function due(): array
    {
        return $this->get(route('dashboard'))->assertOk()->inertiaProps('follow_ups');
    }

    /**
     * @param  array{string, int|null}  ...$expected  The kind and the days it waits
     */
    private function assertDue(array ...$expected): void
    {
        $this->assertSame($expected, array_map(
            fn (array $item) => array_values(Arr::only($item, ['kind', 'waiting_days'])),
            $this->due(),
        ));
    }
}
