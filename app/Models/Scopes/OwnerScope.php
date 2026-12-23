<?php

namespace App\Models\Scopes;

use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * @implements Scope<Model>
 */
class OwnerScope implements Scope
{
    /**
     * @param  bool  $withShared  Also show the records that belong to nobody
     */
    public function __construct(private readonly bool $withShared = false) {}

    public function apply(Builder $builder, Model $model): void
    {
        $userId = app(CurrentUser::class)->id();

        if ($userId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $column = $model->qualifyColumn('user_id');

        $this->withShared
            ? $builder->where(fn (Builder $query) => $query->where($column, $userId)->orWhereNull($column))
            : $builder->where($column, $userId);
    }
}
