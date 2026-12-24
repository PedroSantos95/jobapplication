<?php

namespace App\Support;

use Locale;

class PlaceNames
{
    /** English names that adverts for Portugal use. */
    private const array SAME = ['lisbon' => 'lisboa', 'oporto' => 'porto'];

    /**
     * The code of a country and its names in Portuguese and English.
     *
     * @return list<string>
     */
    public static function ofCountry(?string $code): array
    {
        return $code === null ? [] : array_values(array_filter([
            $code,
            class_exists(Locale::class) ? Locale::getDisplayRegion("-{$code}", 'pt_PT') : null,
            class_exists(Locale::class) ? Locale::getDisplayRegion("-{$code}", 'en') : null,
        ]));
    }

    /**
     * The towns and regions in a location, to compare. The country only
     * counts when there is nothing else.
     *
     * @return list<string>
     */
    public static function towns(?string $location, ?string $country): array
    {
        $names = array_map(
            fn (string $name) => self::SAME[$name] ?? $name,
            array_filter(array_map(SearchText::fold(...), preg_split('~[,;/|()]|\s[-–]\s|\s(?:e|ou|and|or)\s~iu', (string) $location) ?: [])),
        );
        $countries = array_map(SearchText::fold(...), self::ofCountry($country ?? 'PT'));
        $towns = array_diff($names, $countries);

        return array_values(array_unique($towns === [] ? $names : $towns));
    }
}
