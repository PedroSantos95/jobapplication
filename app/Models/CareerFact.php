<?php

namespace App\Models;

use App\Enums\CareerFactKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One fact of a career profile. Its ID never changes and is never reused, so
 * AI results can say which facts they rely on. An achievement has its
 * experience as parent.
 *
 * @property string $id
 * @property int $career_profile_id
 * @property string|null $parent_id
 * @property CareerFactKind $kind
 * @property array<string, mixed> $data
 * @property int $position
 * @property Carbon|null $confirmed_at
 * @property-read CareerProfile $profile
 */
#[Fillable(['parent_id', 'kind', 'data', 'position', 'confirmed_at'])]
class CareerFact extends UserOwnedModel
{
    use HasUlids;

    /**
     * @return BelongsTo<CareerProfile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(CareerProfile::class, 'career_profile_id');
    }

    /**
     * The list this fact is ordered in, itself included.
     *
     * @return Builder<self>
     */
    public function siblings(): Builder
    {
        return self::query()
            ->where('career_profile_id', $this->career_profile_id)
            ->where('kind', $this->kind)
            ->where('parent_id', $this->parent_id)
            ->orderBy('position')
            ->orderBy('id');
    }

    /**
     * @return array{id: string, kind: CareerFactKind, parent_id: string|null, confirmed: bool, data: array<string, mixed>}
     */
    public function forPage(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'parent_id' => $this->parent_id,
            'confirmed' => $this->confirmed_at !== null,
            'data' => $this->data,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CareerFactKind::class,
            'data' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }
}
