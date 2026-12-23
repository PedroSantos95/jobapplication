<?php

namespace App\Support;

use App\Enums\WorkMode;
use Illuminate\Support\Str;
use ResourceBundle;

/**
 * Where a job is, from the free text companies write, such as "Remote - US" or
 * "Lisbon, Portugal / Madrid". What is not certain stays as it was written.
 *
 * The place of a remote job is where the person must live. It is always kept.
 */
final readonly class JobPlaces
{
    private const string REMOTE = '/\b(?:(?:fully|100%)\s+)?(?:remote(?:ly)?|remoto|teletrabalho|work from home|home[- ]based)(?:\s+(?:only|first|friendly))?\b/iu';

    private const string HYBRID = '/\b(?:hybrid|h[ií]brido)\b/iu';

    private const string ON_SITE = '/\b(?:on-?site|in-office|presencial)\b/iu';

    /** Codes that are not also a state of the USA or a province of Canada. */
    private const array CODES = ['PT', 'ES', 'FR', 'GB', 'US', 'BR', 'NL', 'PL', 'IE', 'CH', 'SE'];

    private const array MORE_NAMES = [
        'usa' => 'US', 'u.s' => 'US', 'u.s.a' => 'US', 'united states of america' => 'US', 'uk' => 'GB', 'u.k' => 'GB',
        'great britain' => 'GB', 'england' => 'GB', 'scotland' => 'GB', 'wales' => 'GB', 'northern ireland' => 'GB',
        'czech republic' => 'CZ', 'holland' => 'NL', 'the netherlands' => 'NL',
    ];

    /** Many adverts name only the town. The value is how it is saved. */
    private const array PORTUGAL = [
        'lisbon' => 'Lisboa', 'oporto' => 'Porto', 'azores' => 'Açores',
        'lisboa' => null, 'porto' => null, 'acores' => null, 'madeira' => null, 'funchal' => null, 'ponta delgada' => null,
        'algarve' => null, 'almada' => null, 'aveiro' => null, 'barcelos' => null, 'beja' => null, 'braga' => null,
        'braganca' => null, 'cascais' => null, 'castelo branco' => null, 'coimbra' => null, 'covilha' => null, 'evora' => null,
        'faro' => null, 'figueira da foz' => null, 'fundao' => null, 'guarda' => null, 'guimaraes' => null, 'leiria' => null,
        'loures' => null, 'maia' => null, 'matosinhos' => null, 'oeiras' => null, 'portalegre' => null, 'portimao' => null,
        'santarem' => null, 'setubal' => null, 'sintra' => null, 'torres vedras' => null, 'viana do castelo' => null,
        'vila nova de famalicao' => null, 'vila nova de gaia' => null, 'vila real' => null, 'viseu' => null,
    ];

    private function __construct(
        public ?string $location,
        /** Only when every place is in it. */
        public ?string $country,
        public ?WorkMode $mode,
        public bool $inPortugal,
    ) {}

    /**
     * @param  list<array{string, string|null}>  $places  Each as written, with its country when the source says it apart
     * @param  WorkMode|null  $mode  When the source says it apart
     */
    public static function read(array $places, ?WorkMode $mode = null): self
    {
        $found = [];
        $modes = [];

        foreach ($places as [$text, $country]) {
            $country = self::country((string) $country) ?? (preg_match('/^[a-z]{2}$/i', (string) $country) ? strtoupper((string) $country) : null);

            foreach (preg_split('~\s*[/;|•·]\s*|\s(?:or|ou)\s~iu', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [''] as $part) {
                $modes[] = match (1) {
                    preg_match(self::HYBRID, $part) => WorkMode::Hybrid,
                    preg_match(self::REMOTE, $part) => WorkMode::Remote,
                    preg_match(self::ON_SITE, $part) => WorkMode::OnSite,
                    default => null,
                };
                $found[] = self::place($part, $country);
            }
        }

        // One place that may be remote is enough for the job to be.
        $mode ??= in_array(WorkMode::Remote, $modes, true) ? WorkMode::Remote : (array_values(array_filter($modes))[0] ?? null);

        // "Remote" next to a place adds nothing to it.
        $named = array_filter($found, fn (array $place) => $place['names'] !== [] || $place['country'] !== null);
        $countries = array_unique(array_column($named, 'country'));
        $country = count($countries) === 1 ? reset($countries) : null;

        $names = array_map(fn (array $place) => implode(', ', array_unique($country === null
            ? $place['names']
            // The country is shown apart.
            : array_filter($place['names'], fn (string $name) => self::country($name) !== $country))), $named);
        $location = implode(' / ', array_unique(array_filter($names, fn (string $name) => $name !== '')));

        return new self(
            $location === '' ? null : Str::limit($location, 250, '…'),
            $country,
            $mode,
            in_array('PT', $countries, true),
        );
    }

    /**
     * Whether someone in Portugal may want it. A limit to another country does
     * not hide a remote job.
     */
    public function isWanted(): bool
    {
        return $this->inPortugal || $this->mode === WorkMode::Remote;
    }

    /**
     * @return array{names: list<string>, country: string|null}
     */
    private static function place(string $text, ?string $country): array
    {
        $text = (string) preg_replace([self::REMOTE, self::HYBRID, self::ON_SITE], ',', $text);
        $names = [];

        foreach (preg_split('/[,()\[\]:]|\s[-–—]\s/u', $text) ?: [] as $name) {
            $name = (string) preg_replace('/^[\s\-–—.]+|[\s\-–—]+$/u', '', $name);
            $name = (string) preg_replace('/^(?:in|within|from|em)\s+/iu', '', $name);

            if ($name !== '') {
                $names[] = $name;
            }
        }

        $said = array_values(array_filter(array_map(self::country(...), $names)));
        $country = end($said) ?: $country ?? (array_filter($names, self::isPortuguese(...)) === [] ? null : 'PT');

        if ($country === 'PT') {
            $names = array_map(fn (string $name) => self::PORTUGAL[self::plain($name)] ?? $name, $names);
        }

        return ['names' => $names, 'country' => $country];
    }

    private static function isPortuguese(string $name): bool
    {
        return array_key_exists(self::plain($name), self::PORTUGAL);
    }

    /** The code of a country from its name in English or Portuguese. */
    private static function country(string $name): ?string
    {
        return in_array($name, self::CODES, true) ? $name : self::countries()[self::plain($name)] ?? null;
    }

    /** Without accents, case or what offices add to the name of a town. */
    private static function plain(string $name): string
    {
        $name = Str::of($name)->ascii()->lower()->squish()->rtrim('.')->value();

        return (string) preg_replace('/^(?:greater|metro) | (?:office|hq|area|metropolitan area|district)$/', '', $name);
    }

    /**
     * @return array<string, string>
     */
    private static function countries(): array
    {
        static $countries = null;

        if ($countries === null) {
            $countries = self::MORE_NAMES;

            foreach (['en', 'pt', 'pt_PT'] as $language) {
                foreach (ResourceBundle::create($language, 'ICUDATA-region')?->get('Countries') ?? [] as $code => $name) {
                    // The others are continents and unions.
                    if (is_string($name) && preg_match('/^[A-Z]{2}$/', (string) $code) && ! in_array($code, ['EU', 'EZ', 'UN', 'QO', 'XA', 'XB', 'ZZ'], true)) {
                        $countries[self::plain($name)] ??= $code;
                    }
                }
            }

            // Also a state of the USA.
            unset($countries['georgia']);
        }

        return $countries;
    }
}
