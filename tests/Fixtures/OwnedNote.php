<?php

namespace Tests\Fixtures;

use App\Models\UserOwnedModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A minimal user-owned record, to test the shared scoping on its own.
 *
 * @property int $id
 * @property string $body
 */
#[Fillable(['body', 'user_id'])]
class OwnedNote extends UserOwnedModel
{
    public $timestamps = false;

    public static function createTable(): void
    {
        Schema::create('owned_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('body');
        });
    }
}
