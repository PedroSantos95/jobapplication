<?php

namespace App\Models;

use App\Enums\AiProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;

/**
 * That the plan of one AI reached its limit. Until it resumes, the tasks for
 * that AI stay in the queue. Written only by HelperTaskQueue.
 *
 * @property int $id
 * @property AiProvider $ai_provider
 * @property CarbonImmutable $resumes_at
 * @property bool $is_guess Nobody said when the limit resets, so this is only when to try again.
 */
#[Fillable(['ai_provider', 'resumes_at', 'is_guess'])]
class AiPause extends UserOwnedModel
{
    public $timestamps = false;

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('resumes_at', '>', now());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ai_provider' => AiProvider::class, 'resumes_at' => 'datetime', 'is_guess' => 'boolean'];
    }
}
