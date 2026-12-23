<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Support\Str;

/**
 * A computer linked to a person's account. Its token only opens the helper
 * API. Deleting the record ends its access.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 */
#[Fillable(['name'])]
#[Hidden(['token_hash'])]
class Helper extends UserOwnedModel
{
    /**
     * Link a helper to the current person. The token is only known now: the
     * database keeps its hash.
     *
     * @return array{self, string}
     */
    public static function link(string $name): array
    {
        $token = Str::random(64);
        $helper = new self(['name' => $name]);
        $helper->token_hash = self::hash($token);
        $helper->save();

        return [$helper, $token];
    }

    /**
     * The token says who the person is, so this one lookup runs before there
     * is a current user. Everything after it uses the normal scope.
     */
    public static function findByToken(string $token): ?self
    {
        return self::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->with('user')
            ->where('token_hash', self::hash($token))
            ->first();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
