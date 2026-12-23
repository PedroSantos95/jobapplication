<?php

namespace App\Models;

use App\Enums\ApplicationEventKind;
use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Enums\SentVia;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of the history of an application. Written only by
 * ApplicationStatus and never changed. To know what counts after the
 * corrections, use Application::standingEvents().
 *
 * @property int $id
 * @property int $application_id
 * @property ApplicationEventKind $kind
 * @property ApplicationState|null $from_state Null when the application was created.
 * @property ApplicationState $to_state The same as before for a note.
 * @property ApplicationEventSource $source
 * @property int|null $corrects_id The event a correction or an undo is about.
 * @property SentVia|null $sent_via
 * @property CarbonImmutable|null $interview_at When the interview is, also in the future.
 * @property string|null $note
 * @property CarbonImmutable $occurred_at When it happened. A past day given without time is at noon in Lisbon.
 * @property CarbonImmutable $recorded_at When the app got to know.
 */
#[Fillable([
    'application_id', 'kind', 'from_state', 'to_state', 'source', 'corrects_id', 'sent_via', 'interview_at', 'note',
    'occurred_at', 'recorded_at',
])]
class ApplicationEvent extends UserOwnedModel
{
    public $timestamps = false;

    protected static function booted(): void
    {
        parent::booted();

        static::updating(fn () => throw new LogicException('The history of an application is never changed.'));
        static::deleting(fn () => throw new LogicException('The history of an application is never erased.'));
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ApplicationEventKind::class,
            'from_state' => ApplicationState::class,
            'to_state' => ApplicationState::class,
            'source' => ApplicationEventSource::class,
            'sent_via' => SentVia::class,
            'interview_at' => 'datetime',
            'occurred_at' => 'datetime',
            'recorded_at' => 'datetime',
        ];
    }
}
