<?php

namespace App\Models;

use App\Enums\CareerFactKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fact the AI found in a CV, until the person accepts or refuses it. It is
 * not part of the profile and may still lack something a fact needs.
 *
 * An achievement waits under the proposed experience in `parent_id`. Once
 * that one is decided, `parent_fact_id` says where in the profile it goes.
 *
 * @property string $id
 * @property int $career_import_id
 * @property string|null $parent_id
 * @property string|null $parent_fact_id
 * @property CareerFactKind $kind
 * @property array<string, mixed> $data
 * @property string|null $quote The piece of the CV it came from. Empty when the CV does not have it.
 * @property bool $edited Whether the person changed it.
 * @property int $position
 * @property-read CareerImport $import
 */
#[Fillable(['parent_id', 'parent_fact_id', 'kind', 'data', 'quote', 'edited', 'position'])]
class CareerProposal extends UserOwnedModel
{
    use HasUlids;

    /**
     * @return BelongsTo<CareerImport, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(CareerImport::class, 'career_import_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CareerFactKind::class,
            'data' => 'array',
            'edited' => 'boolean',
        ];
    }
}
