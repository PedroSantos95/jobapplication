<?php

namespace App\Support;

use App\Enums\CareerFactKind;
use App\Models\ApplicationDraft;
use App\Models\CareerProfile;
use Illuminate\Support\Arr;

/**
 * What may be written in an application form without asking, by the person or
 * by the helper. The contacts are those of the approved CV, and the rest is
 * confirmed in the profile. Null is what the person did not say.
 */
class FormFacts
{
    /**
     * @return array<string, mixed>
     */
    public static function of(ApplicationDraft $draft): array
    {
        $profile = CareerProfile::current()->confirmedData();
        $only = fn (?array $from, array $fields) => array_map(fn (string $field) => $from[$field] ?? null, array_combine($fields, $fields));

        return [
            'contact' => $only($draft->content['cv']['contact'], ['name', 'email', 'phone', 'location']),
            'links' => array_map(fn (array $link) => Arr::only($link, ['label', 'url']), $profile['links']),
            CareerFactKind::Preferences->value => $only($profile['preferences'], ['salary_amount', 'salary_period', 'notice_period_days', 'right_to_work_eu']),
        ];
    }
}
