<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A setting that applies to the whole installation. Read and change it only
 * through the methods here, so that every change is recorded.
 *
 * @property string $key
 * @property mixed $value
 */
class AppSetting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Whether a switch is on. Anything but a readable `true` counts as off.
     */
    public static function isOn(string $key): bool
    {
        try {
            return self::query()->find($key)?->value === true;
        } catch (QueryException $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Set a switch and record who did it. Setting it to what it already is
     * records nothing.
     */
    public static function turn(string $key, bool $on, User $by): void
    {
        DB::transaction(function () use ($key, $on, $by): void {
            // So there is always a row to lock, and two changes take turns.
            self::query()->insertOrIgnore(['key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            $setting = self::query()->lockForUpdate()->findOrFail($key);

            if (($setting->value === true) === $on) {
                return;
            }

            $setting->forceFill(['value' => $on])->save();
            (new AppSettingChange)->forceFill(['key' => $key, 'value' => $on, 'changed_by' => $by->id])->save();
        });
    }

    public static function lastChange(string $key): ?AppSettingChange
    {
        return AppSettingChange::query()->with('author')->where('key', $key)->latest('id')->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
