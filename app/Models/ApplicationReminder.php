<?php

namespace App\Models;

use App\Enums\ReminderChoice;
use App\Enums\ReminderKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reminder the person wrote, or what they decided about an automatic one.
 * The automatic ones are not kept: FollowUps works them out. Written only by
 * DecideReminder.
 *
 * @property int $id
 * @property int $application_id
 * @property ReminderKind $kind
 * @property int|null $event_id The sending an automatic one is about.
 * @property string|null $remind_on A day in Lisbon, such as `2027-01-05`.
 * @property string|null $note
 * @property ReminderChoice|null $outcome Null while it is open.
 * @property CarbonImmutable|null $decided_at
 * @property-read Application $application
 */
#[Fillable(['application_id', 'kind', 'event_id', 'remind_on', 'note', 'outcome', 'decided_at'])]
class ApplicationReminder extends UserOwnedModel
{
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
            'kind' => ReminderKind::class,
            'outcome' => ReminderChoice::class,
            'decided_at' => 'datetime',
        ];
    }
}
