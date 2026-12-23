<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A short code that links one computer to a person's account. It works once
 * and for a few minutes, and a new one replaces the previous one.
 *
 * @property int $id
 * @property string $code_hash
 * @property CarbonImmutable $expires_at
 */
#[Hidden(['code_hash'])]
class HelperLinkCode extends UserOwnedModel
{
    /** Without characters that are easy to confuse, such as 0 and O. */
    private const string ALPHABET = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';

    private const int LENGTH = 8;

    /**
     * Create a code for the current person. It is only known now: the database
     * keeps its hash.
     *
     * @return array{self, string}
     */
    public static function issue(): array
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        $record = new self;
        $record->code_hash = self::hash($code);
        $record->expires_at = now()->addMinutes((int) config('helper.link_code_minutes'));

        DB::transaction(function () use ($record): void {
            self::query()->delete();
            $record->save();
        });

        return [$record, substr($code, 0, 4).'-'.substr($code, 4)];
    }

    /**
     * Use up a code and return whose it was, or null when it is unknown, used
     * or too old. The code says who the person is, so this one lookup runs
     * before there is a current user.
     */
    public static function redeem(string $code): ?User
    {
        $record = self::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->with('user')
            ->where('code_hash', self::hash($code))
            ->where('expires_at', '>', now())
            ->first();

        if ($record === null) {
            return null;
        }

        // Of two computers at once, only the one that deletes it gets in.
        $deleted = self::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($record->id)
            ->delete();

        return $deleted === 1 ? $record->user : null;
    }

    /** With the application key, because a code is too short for a plain hash. */
    private static function hash(string $code): string
    {
        $code = (string) preg_replace('/[^A-Z0-9]/', '', Str::upper($code));

        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
