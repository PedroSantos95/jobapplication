<?php

namespace App\Http\Controllers;

use App\Actions\DecideReminder;
use App\Enums\ReminderChoice;
use App\Enums\ReminderKind;
use App\Models\Application;
use App\Models\ApplicationReminder;
use App\Support\FollowUps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Reminders, from Início and from the page of an application. Each one goes
 * back to where it was made.
 */
class ReminderController extends Controller
{
    public function __construct(private DecideReminder $reminders) {}

    public function store(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate([
            'day' => ['required', ...$this->dayRules('after_or_equal')],
            'note' => ['required', 'string', 'max:500'],
        ], ['day.after_or_equal' => __('follow_ups.past_day')], $this->names());

        $this->reminders->add($application, $data['day'], $data['note']);
        $this->toast('success', __('follow_ups.added'));

        return back();
    }

    public function update(Request $request, ApplicationReminder $reminder): RedirectResponse
    {
        Gate::authorize('update', $reminder);
        [$choice, $day] = $this->choice($request);

        return $this->answer($choice, $this->reminders->own($reminder, $choice, $day));
    }

    /**
     * An automatic reminder has no record, so the page says which it saw.
     */
    public function automatic(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate([
            'kind' => ['required', Rule::in([ReminderKind::FollowUp->value, ReminderKind::Close->value])],
            'event' => ['required', 'integer'],
        ]);
        [$choice, $day] = $this->choice($request);

        return $this->answer($choice, $this->reminders->automatic(
            $application, ReminderKind::from($data['kind']), (int) $data['event'], $choice, $day,
        ));
    }

    public function days(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['days' => ['required', 'integer', 'between:1,'.FollowUps::MAX_DAYS]],
            attributes: ['days' => __('follow_ups.field.days')],
        );
        $request->user()->forceFill(['follow_up_days' => (int) $data['days']])->save();

        return back();
    }

    /**
     * @return array{ReminderChoice, string|null}
     */
    private function choice(Request $request): array
    {
        $data = $request->validate([
            'choice' => ['required', Rule::enum(ReminderChoice::class)],
            'day' => ['exclude_unless:choice,postponed', 'required', ...$this->dayRules('after')],
        ], ['day.after' => __('follow_ups.not_later')], $this->names());

        return [ReminderChoice::from($data['choice']), $data['day'] ?? null];
    }

    /**
     * @return list<string>
     */
    private function dayRules(string $fromToday): array
    {
        $today = FollowUps::today();

        return ['date_format:Y-m-d', "{$fromToday}:{$today}", 'before_or_equal:'.Date::parse($today)->addYears(2)->toDateString()];
    }

    /**
     * @return array<string, string>
     */
    private function names(): array
    {
        return ['day' => __('follow_ups.field.day'), 'note' => __('follow_ups.field.note')];
    }

    private function answer(ReminderChoice $choice, bool $done): RedirectResponse
    {
        $done ? $this->toast('success', __("follow_ups.saved.{$choice->value}")) : $this->toast('info', __('follow_ups.gone'));

        return back();
    }

    private function toast(string $type, string $message): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);
    }
}
