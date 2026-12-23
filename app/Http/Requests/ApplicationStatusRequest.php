<?php

namespace App\Http\Requests;

use App\Enums\ApplicationState;
use App\Enums\SentVia;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * What the person says happened to an application. Days and times are the
 * ones in Lisbon. `seen` is the last change on their screen, and an empty
 * `state` in a correction means that it never happened.
 */
class ApplicationStatusRequest extends FormRequest
{
    private const string TIME_ZONE = 'Europe/Lisbon';

    public function authorize(): bool
    {
        Gate::authorize('update', $this->route('application'));

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $undo = $this->isCorrection() && $this->input('state') === null;

        return [
            'state' => [$this->isCorrection() ? 'nullable' : 'required', Rule::enum(ApplicationState::class)],
            'seen' => ['required', 'integer'],
            'day' => [
                $undo ? 'exclude' : 'required', 'date_format:Y-m-d', 'after:2000-01-01',
                'before_or_equal:'.now(self::TIME_ZONE)->toDateString(),
            ],
            'sent_via' => ['exclude_unless:state,sent', 'required', Rule::enum(SentVia::class)],
            'interview_at' => ['exclude_unless:state,interview', 'nullable', 'date_format:Y-m-d\TH:i', 'after:2000-01-01'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['day.before_or_equal' => __('applications.status.future_day')];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'state' => __('applications.status.field.state'),
            'day' => __('applications.status.field.day'),
            'sent_via' => __('applications.status.field.sent_via'),
            'interview_at' => __('applications.status.field.interview_at'),
            'note' => __('applications.status.field.note'),
        ];
    }

    public function state(): ?ApplicationState
    {
        return $this->enum('state', ApplicationState::class);
    }

    /**
     * @param  CarbonImmutable|null  $before  The time a correction replaces. It stays when the day is the same.
     * @return array{occurred_at?: CarbonImmutable, sent_via: SentVia|null, interview_at: CarbonImmutable|null, note: string|null}
     */
    public function details(?CarbonImmutable $before = null): array
    {
        $data = $this->validated();

        return [
            ...(isset($data['day']) ? ['occurred_at' => $this->momentOf($data['day'], $before)] : []),
            'sent_via' => isset($data['sent_via']) ? SentVia::from($data['sent_via']) : null,
            'interview_at' => isset($data['interview_at'])
                ? Date::createFromFormat('Y-m-d\TH:i', $data['interview_at'], self::TIME_ZONE)->utc()->toImmutable()
                : null,
            'note' => $data['note'] ?? null,
        ];
    }

    /**
     * Today is now. Another day has no time, so it is at noon.
     */
    private function momentOf(string $day, ?CarbonImmutable $before): CarbonImmutable
    {
        return match ($day) {
            $before?->setTimezone(self::TIME_ZONE)->toDateString() => $before,
            now(self::TIME_ZONE)->toDateString() => now()->toImmutable(),
            default => Date::parse("{$day} 12:00", self::TIME_ZONE)->utc()->toImmutable(),
        };
    }

    private function isCorrection(): bool
    {
        return $this->routeIs('applications.correct');
    }
}
