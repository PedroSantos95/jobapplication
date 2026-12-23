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
    public function apply(Builder $builder, Model $model): void
    {
        $userId = app(CurrentUser::class)->id();

        if ($userId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('user_id'), $userId);
    }
}
