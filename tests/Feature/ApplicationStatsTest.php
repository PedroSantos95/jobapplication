<?php

namespace Tests\Feature;

use App\Actions\ApplicationStatus;
use App\Actions\TrackApplication;
use App\Enums\ApplicationEventKind;
use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Enums\SentVia;
use App\Models\Application;
use App\Models\FitAssessment;
use App\Models\Helper;
use App\Models\JobPosting;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApplicationTestCase;

class ApplicationStatsTest extends ApplicationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday. The last 30 days start on the 1st of June, a Tuesday, and the last 90 on the 2nd of April.
        $this->travelTo('2027-06-30 12:00:00');
    }

    public function test_every_number_and_its_list_match_a_history_worked_out_by_hand(): void
    {
        $history = $this->history();

        $expected = [
            '30' => ['sent' => ['F', 'E', 'D', 'C', 'B', 'A'], 'replied' => ['D', 'C', 'B'], 'interview' => ['C'], 'offer' => ['C'], 'rejected' => ['B']],
            '90' => ['sent' => ['F', 'E', 'D', 'C', 'B', 'A', 'H', 'G'], 'replied' => ['D', 'C', 'B', 'H', 'G'], 'interview' => ['C', 'G'], 'offer' => ['C'], 'rejected' => ['B', 'H']],
            'all' => ['sent' => ['F', 'E', 'D', 'C', 'B', 'A', 'H', 'G', 'I'], 'replied' => ['D', 'C', 'B', 'H', 'G', 'I'], 'interview' => ['C', 'G'], 'offer' => ['C'], 'rejected' => ['B', 'H', 'I']],
        ];

        foreach ($expected as $period => $measures) {
            $this->assertSame(array_map(count(...), $measures), $this->stats((string) $period)['counts'], (string) $period);

            foreach ($measures as $measure => $names) {
                $this->assertSame(
                    array_map(fn (string $name) => $history[$name]->id, $names),
                    $this->listed(['period' => $period, 'measure' => $measure]),
                    "{$period} {$measure}",
                );
            }
        }
    }

    public function test_the_median_counts_calendar_days_to_the_first_answer_when_there_are_enough(): void
    {
        $this->history();

        // B 5, C 7 and D 10 days.
        $this->assertNull($this->stats('30')['median_days']);
        // With G 40 and H 20: 5, 7, 10, 20, 40.
        $this->assertEquals(10, $this->stats('90')['median_days']);
        // With I 1: 1, 5, 7, 10, 20, 40.
        $this->assertEquals(8.5, $this->stats('all')['median_days']);
    }

    public function test_the_chart_adds_up_to_the_totals_and_each_bar_opens_its_applications(): void
    {
        $history = $this->history();
        $weeks = $this->stats('30')['weeks'];

        $this->assertSame([
            ['start' => '2027-05-31', 'sent' => 2, 'replied' => 0],
            ['start' => '2027-06-07', 'sent' => 1, 'replied' => 1],
            ['start' => '2027-06-14', 'sent' => 2, 'replied' => 1],
            ['start' => '2027-06-21', 'sent' => 0, 'replied' => 1],
            ['start' => '2027-06-28', 'sent' => 1, 'replied' => 0],
        ], $weeks);
        $this->assertSame([$history['B']->id, $history['A']->id], $this->listed(['period' => '30', 'measure' => 'sent', 'week' => '2027-05-31']));
        $this->assertSame([$history['B']->id], $this->listed(['period' => '30', 'measure' => 'replied', 'week' => '2027-06-07']));
        $this->assertSame([], $this->listed(['period' => '30', 'measure' => 'sent', 'week' => '2027-06-21']));

        foreach (['90', 'all'] as $period) {
            $stats = $this->stats($period);
            $this->assertSame($stats['counts']['sent'], array_sum(array_column($stats['weeks'], 'sent')));
            $this->assertSame($stats['counts']['replied'], array_sum(array_column($stats['weeks'], 'replied')));
        }
    }

    public function test_correcting_a_state_corrects_the_numbers(): void
    {
        $application = $this->send('2027-06-10');
        $this->change($application, ApplicationState::Rejected, '2027-06-12');
        $this->assertCounts(['sent' => 1, 'replied' => 1, 'interview' => 0, 'offer' => 0, 'rejected' => 1]);

        // It was an interview.
        $tracking = app(TrackApplication::class);
        $tracking->correct($application, ApplicationState::Interview, $application->refresh()->lastChangeId(), ['occurred_at' => $this->noon('2027-06-14')]);
        $this->assertCounts(['sent' => 1, 'replied' => 1, 'interview' => 1, 'offer' => 0, 'rejected' => 0]);
        $this->assertSame([], $this->listed(['period' => '90', 'measure' => 'rejected']));

        // It never happened.
        $tracking->correct($application, null, $application->refresh()->lastChangeId());
        $this->assertCounts(['sent' => 1, 'replied' => 0, 'interview' => 0, 'offer' => 0, 'rejected' => 0]);

        // It was sent before the last 90 days.
        $sent = $application->events()->where('to_state', ApplicationState::Sent)->min('id');
        app(ApplicationStatus::class)->write($application->refresh(), ApplicationState::Sent, ApplicationEventKind::Correction, ApplicationEventSource::User, ['occurred_at' => $this->noon('2027-04-01'), 'corrects_id' => $sent]);
        $this->assertCounts(['sent' => 0, 'replied' => 0, 'interview' => 0, 'offer' => 0, 'rejected' => 0]);
        $this->assertSame(1, $this->stats('all')['counts']['sent']);

        // It was never sent.
        app(ApplicationStatus::class)->write($application->refresh(), ApplicationState::Approved, ApplicationEventKind::Undo, ApplicationEventSource::User);
        $this->assertSame(0, $this->stats('all')['counts']['sent']);
        $this->assertSame('send', $this->get(route('dashboard'))->inertiaProps('next_step'));
    }

    public function test_the_first_day_of_a_period_is_a_day_in_lisbon(): void
    {
        // 23:59 on the 31st of May in Lisbon, and midnight.
        $this->send('2027-05-31 22:59:00');
        $this->assertSame(0, $this->stats('30')['counts']['sent']);
        $this->send('2027-05-31 23:00:00');
        $this->assertSame(1, $this->stats('30')['counts']['sent']);

        // After midnight in Lisbon, still the 30th in UTC.
        $this->travelTo('2027-06-30 23:30:00');
        $this->assertSame(0, $this->stats('30')['counts']['sent']);
    }

    public function test_giving_up_is_not_an_answer_and_what_was_never_sent_does_not_count(): void
    {
        $this->change($this->send('2027-06-10'), ApplicationState::Withdrawn, '2027-06-12');
        $this->change($this->approved(), ApplicationState::Withdrawn, '2027-06-12');
        $this->approved();

        $this->assertCounts(['sent' => 1, 'replied' => 0, 'interview' => 0, 'offer' => 0, 'rejected' => 0]);
    }

    public function test_an_answer_recorded_after_a_later_one_is_still_the_first(): void
    {
        $application = $this->send('2027-06-01');
        $this->change($application, ApplicationState::Interview, '2027-06-20');
        $this->change($application, ApplicationState::Replied, '2027-06-08');

        $this->assertSame([$application->id], $this->listed(['period' => '30', 'measure' => 'replied', 'week' => '2027-06-07']));
        $this->assertSame([], $this->listed(['period' => '30', 'measure' => 'replied', 'week' => '2027-06-14']));
    }

    public function test_results_are_compared_by_source_way_language_and_fit(): void
    {
        $one = $this->send('2027-06-10', ['source' => 'itjobs'], SentVia::Email, 'en');
        $this->assess($one->job_posting_id, 70, '2027-06-09');
        // A later one does not move it to another range.
        $this->assess($one->job_posting_id, 10, '2027-06-11');
        $this->change($one, ApplicationState::Replied, '2027-06-12');

        $two = $this->send('2027-06-11', ['source' => 'itjobs'], SentVia::LinkedIn);
        $this->assess($two->job_posting_id, 69, '2027-06-11');
        $three = $this->send('2027-06-12', ['source' => 'text'], SentVia::Email);
        $this->assess($three->job_posting_id, 39, '2027-06-01');
        $four = $this->send('2027-06-13', null, null);

        $groups = collect($this->stats('30')['groups'])->map(fn (array $groups) => collect($groups)
            ->mapWithKeys(fn (array $group) => [$group['key'] => [$group['counts']['sent'], $group['counts']['replied']]])->all())->all();
        $this->assertSame([
            'source' => ['text' => [1, 0], 'itjobs' => [2, 1], 'unknown' => [1, 0]],
            'sent_via' => ['email' => [2, 1], 'linkedin' => [1, 0], 'unknown' => [1, 0]],
            'language' => ['pt' => [3, 0], 'en' => [1, 1]],
            'fit' => ['high' => [1, 1], 'medium' => [1, 0], 'low' => [1, 0], 'unknown' => [1, 0]],
        ], $groups);

        $list = fn (string $by, string $group, string $measure = 'sent') => $this->listed(['period' => '30', 'measure' => $measure, 'by' => $by, 'group' => $group]);
        $this->assertSame([$two->id, $one->id], $list('source', 'itjobs'));
        $this->assertSame([$one->id], $list('source', 'itjobs', 'replied'));
        $this->assertSame([$four->id], $list('sent_via', 'unknown'));
        $this->assertSame([$one->id], $list('language', 'en'));
        $this->assertSame([$two->id], $list('fit', 'medium'));
        $this->assertSame([], $list('source', 'ashby'));
    }

    public function test_the_score_of_the_same_job_from_another_source_counts(): void
    {
        $application = $this->send('2027-06-10', ['source' => 'text']);
        $same = $this->job(['source' => 'link']);
        $same->forceFill(['group_id' => $application->job_posting_id])->save();
        JobPosting::query()->findOrFail($application->job_posting_id)->forceFill(['group_id' => $application->job_posting_id])->save();
        $this->assess($same->id, 80, '2027-06-09');

        $this->assertSame('high', $this->stats('30')['groups']['fit'][0]['key']);
    }

    public function test_the_language_is_that_of_the_version_that_was_sent(): void
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();
        $this->post(route('applications.approve', $application), ['version' => 1]);
        $application->refresh()->forceFill(['language' => 'en'])->save();
        app(TrackApplication::class)->change($application, ApplicationState::Sent, $application->lastChangeId(), ['sent_via' => SentVia::Email]);

        $this->assertSame('pt', $this->stats('30')['groups']['language'][0]['key']);
    }

    public function test_the_page_knows_from_how_many_applications_to_compare(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->send('2027-06-10');
        }

        $stats = $this->stats('30');
        $this->assertSame(9, $stats['counts']['sent']);
        $this->assertLessThan($stats['compare_from'], $stats['counts']['sent']);

        $this->send('2027-06-10');
        $stats = $this->stats('30');
        $this->assertSame(10, $stats['counts']['sent']);
        $this->assertSame(10, $stats['compare_from']);
    }

    public function test_an_empty_dashboard_points_to_the_next_step(): void
    {
        $assertNext = fn (?string $step) => $this->assertSame($step, $this->get(route('dashboard'))->assertOk()->inertiaProps('next_step'));

        $assertNext('profile');
        $this->addProfile();
        $assertNext('helper');
        Helper::link('Portátil');
        $assertNext('apply');
        $this->job->delete();
        $assertNext('job');
        $this->assertSame(0, $this->stats('all')['counts']['sent']);
        $this->assertSame([], $this->stats('all')['weeks']);

        $application = $this->create();
        $assertNext('open');
        app(ApplicationStatus::class)->move($application, ApplicationState::InReview);
        $assertNext('review');
        app(ApplicationStatus::class)->move($application, ApplicationState::Approved);
        $assertNext('send');
        app(ApplicationStatus::class)->move($application, ApplicationState::Sent);
        $assertNext(null);
    }

    public function test_nobody_sees_the_results_of_someone_else(): void
    {
        $mine = $this->send('2027-06-10', ['source' => 'itjobs']);
        $this->change($mine, ApplicationState::Interview, '2027-06-12');

        $this->actingAs($this->other);
        $this->assertCounts(['sent' => 0, 'replied' => 0, 'interview' => 0, 'offer' => 0, 'rejected' => 0]);
        $this->assertSame([], $this->listed(['period' => 'all', 'measure' => 'sent']));
        $this->assertSame([], $this->listed(['period' => 'all', 'measure' => 'sent', 'by' => 'source', 'group' => 'itjobs']));
        $theirs = $this->send('2027-06-11');
        $this->assertSame([$theirs->id], $this->listed(['period' => 'all', 'measure' => 'sent']));
        $this->get(route('applications.show', $mine))->assertNotFound();

        $this->actingAs($this->user);
        $this->assertSame([$mine->id], $this->listed(['period' => 'all', 'measure' => 'sent']));
        auth()->logout();
        $this->get(route('applications.results', ['period' => 'all', 'measure' => 'sent']))->assertRedirect(route('login'));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('changedAddresses')]
    public function test_a_changed_address_is_not_found(array $query): void
    {
        $this->get(route('applications.results', $query))->assertNotFound();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function changedAddresses(): array
    {
        $valid = ['period' => '30', 'measure' => 'sent'];

        return [
            'nothing' => [[]],
            'period' => [['period' => '31'] + $valid],
            'measure' => [['measure' => 'draft'] + $valid],
            'list' => [['measure' => ['sent']] + $valid],
            'dimension' => [$valid + ['by' => 'company', 'group' => 'x']],
            'no group' => [$valid + ['by' => 'source']],
            'no dimension' => [$valid + ['group' => 'text']],
            'group of another' => [$valid + ['by' => 'language', 'group' => 'text']],
            'week' => [$valid + ['week' => 'ontem']],
            'week of a measure without one' => [['measure' => 'offer', 'week' => '2027-06-07'] + $valid],
        ];
    }

    public function test_an_unknown_period_on_the_dashboard_is_the_usual_one(): void
    {
        $this->assertSame('90', $this->get(route('dashboard'))->inertiaProps('stats.period'));
        $this->assertSame('90', $this->stats('7')['period']);
        $this->assertSame('90', $this->get(route('dashboard', ['period' => ['30']]))->assertOk()->inertiaProps('stats.period'));
    }

    /**
     * By name, not in the order they were sent.
     *
     * @return array<string, Application>
     */
    private function history(): array
    {
        $history = [
            // No answer, on the first day of the last 30.
            'A' => $this->send('2027-06-01'),
            // Only a rejection.
            'B' => $this->send('2027-06-03'),
            // An interview without an earlier reply, and then an offer.
            'C' => $this->send('2027-06-09'),
            // A rejection that was corrected to a reply.
            'D' => $this->send('2027-06-14'),
            // A rejection that never happened.
            'E' => $this->send('2027-06-20'),
            'F' => $this->send('2027-06-30 10:00:00'),
            // On the first day of the last 90, answered in the last 30.
            'G' => $this->send('2027-04-02'),
            // The day before the last 30. A reply, and then a rejection.
            'H' => $this->send('2027-05-31'),
            // The day before the last 90.
            'I' => $this->send('2027-04-01'),
        ];

        $this->change($history['B'], ApplicationState::Rejected, '2027-06-08');
        $this->change($history['C'], ApplicationState::Interview, '2027-06-16');
        $this->change($history['C'], ApplicationState::Offer, '2027-06-29');
        $this->change($history['D'], ApplicationState::Rejected, '2027-06-23');
        $tracking = app(TrackApplication::class);
        $tracking->correct($history['D'], ApplicationState::Replied, $history['D']->refresh()->lastChangeId(), ['occurred_at' => $this->noon('2027-06-24')]);
        $this->change($history['E'], ApplicationState::Rejected, '2027-06-25');
        $tracking->correct($history['E'], null, $history['E']->refresh()->lastChangeId());
        $this->change($history['G'], ApplicationState::Interview, '2027-05-12');
        $this->change($history['H'], ApplicationState::Replied, '2027-06-20');
        $this->change($history['H'], ApplicationState::Rejected, '2027-06-22');
        $this->change($history['I'], ApplicationState::Rejected, '2027-04-02');

        return $history;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function job(array $data = []): JobPosting
    {
        return JobPosting::create(['source' => 'text', 'title' => 'Programadora', 'company' => 'Empresa Nova', 'description' => self::ADVERT, ...$data]);
    }

    /**
     * @param  array<string, mixed>|null  $job  Null for one whose job is gone
     */
    private function create(?array $job = [], string $language = 'pt'): Application
    {
        $application = Application::create([
            'job_posting_id' => $job === null ? null : $this->job($job)->id, 'language' => $language,
            'job_title' => 'Programadora', 'job_company' => 'Empresa Nova', 'job_description' => self::ADVERT,
        ]);
        app(ApplicationStatus::class)->created($application);

        return $application;
    }

    private function approved(): Application
    {
        $application = $this->create();
        app(ApplicationStatus::class)->move($application, ApplicationState::Approved);

        return $application;
    }

    /**
     * Without its texts, which do not matter here.
     *
     * @param  array<string, mixed>|null  $job
     * @param  string  $at  A day, or a time in UTC
     */
    private function send(string $at, ?array $job = [], ?SentVia $via = SentVia::Email, string $language = 'pt'): Application
    {
        $application = $this->create($job, $language);
        app(ApplicationStatus::class)->move($application, ApplicationState::Approved);
        app(ApplicationStatus::class)->write($application, ApplicationState::Sent, ApplicationEventKind::Change, ApplicationEventSource::User, [
            'occurred_at' => strlen($at) === 10 ? $this->noon($at) : CarbonImmutable::parse($at, 'UTC'), 'sent_via' => $via,
        ]);

        return $application;
    }

    private function change(Application $application, ApplicationState $to, string $day): void
    {
        app(TrackApplication::class)->change($application, $to, $application->refresh()->lastChangeId(), ['occurred_at' => $this->noon($day)]);
    }

    private function assess(?int $job, int $score, string $day): void
    {
        FitAssessment::create([
            'job_posting_id' => $job, 'profile_version' => str_repeat('a', 64), 'advert_hash' => str_repeat('b', 64), 'prompt_version' => 1,
            'rules' => ['conflicts' => [], 'confirm' => []], 'assessed_at' => $this->noon($day), 'score' => $score,
        ]);
    }

    private function noon(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse("{$day} 12:00", 'Europe/Lisbon')->utc();
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(string $period): array
    {
        return $this->get(route('dashboard', ['period' => $period]))->assertOk()->inertiaProps('stats');
    }

    /**
     * @param  array<string, int>  $expected
     */
    private function assertCounts(array $expected): void
    {
        $this->assertSame($expected, $this->stats('90')['counts']);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<int>
     */
    private function listed(array $query): array
    {
        return array_column($this->get(route('applications.results', $query))->assertOk()->inertiaProps('applications'), 'id');
    }
}
