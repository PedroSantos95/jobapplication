<?php

namespace App\Support;

use App\Enums\ContractType;
use App\Enums\SalaryPeriod;
use App\Enums\WorkMode;
use App\Exceptions\UnreadableJobPage;
use Dom\HTMLDocument;
use Exception;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use ValueError;

/**
 * Reads the job that a page describes for search engines, as `JobPosting`
 * JSON-LD. Everything in it is untrusted: what does not fit is left out.
 */
class JobPageReader
{
    public function __construct(private PublicPageFetcher $fetcher) {}

    /**
     * The fields SaveJobPosting takes, null when the page does not have them.
     *
     * @return array<string, string|float|null>
     *
     * @throws UnreadableJobPage
     */
    public function read(JobLink $link): array
    {
        $page = $this->fetcher->fetch($link);
        $posting = $this->pick($this->postings($this->parse($page['html'], $page['charset'])), $link);

        return $this->fields($posting);
    }

    /**
     * The same for a `JobPosting` that was read elsewhere.
     *
     * @param  array<mixed>  $posting
     * @return array<string, string|float|null>
     */
    public function fields(array $posting): array
    {
        $description = is_string($posting['description'] ?? null) ? HtmlToText::convert($posting['description']) : '';

        return [
            'title' => $this->text($posting['title'] ?? $posting['name'] ?? null),
            'company' => $this->text($posting['hiringOrganization'] ?? null),
            ...$this->place($posting),
            'work_mode' => $this->isRemote($posting) ? WorkMode::Remote->value : null,
            'contract_type' => $this->contractType($posting['employmentType'] ?? null),
            ...$this->salary($posting['baseSalary'] ?? null),
            'language' => $this->language($posting['inLanguage'] ?? null),
            'description' => $description === '' ? null : mb_substr($description, 0, 50000),
            'published_at' => $this->instant($posting['datePosted'] ?? null),
            'expires_at' => $this->instant($posting['validThrough'] ?? null, endOfDay: true),
        ];
    }

    private function parse(string $html, ?string $charset): HTMLDocument
    {
        try {
            return HTMLDocument::createFromString($html, LIBXML_NOERROR, $charset);
        } catch (ValueError) {
            // The server named an encoding that does not exist.
            return HTMLDocument::createFromString($html, LIBXML_NOERROR);
        }
    }

    /**
     * @return list<array<mixed>>
     */
    private function postings(HTMLDocument $document): array
    {
        $found = [];

        foreach ($document->querySelectorAll('script[type="application/ld+json" i]') as $script) {
            // Line breaks inside a string are not valid JSON, but common.
            $json = preg_replace('/[\x00-\x1F]+/', ' ', $script->textContent ?? '');
            $data = json_decode((string) $json, true, 32, JSON_INVALID_UTF8_SUBSTITUTE);

            if (is_array($data)) {
                $this->collect($data, $found);
            }
        }

        return $found;
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<array<mixed>>  $found
     */
    private function collect(array $data, array &$found): void
    {
        foreach ((array) ($data['@type'] ?? []) as $type) {
            if (is_string($type) && preg_match('~(^|[:/])JobPosting$~', $type)) {
                $found[] = $data;

                return;
            }
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $this->collect($value, $found);
            }
        }
    }

    /**
     * A page with several jobs is a list. Only take the one the link is for.
     *
     * @param  list<array<mixed>>  $postings
     * @return array<mixed>
     */
    private function pick(array $postings, JobLink $link): array
    {
        if (count($postings) > 1) {
            $postings = array_values(array_filter($postings, fn (array $posting) => is_string($posting['url'] ?? null)
                && JobLink::parse($posting['url'])?->normalized() === $link->normalized()));
        }

        return $postings[0] ?? throw UnreadableJobPage::failed();
    }

    /**
     * One line of text, from a string or from something with a name.
     */
    private function text(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['name'] ?? $value[0]['name'] ?? $value[0] ?? null;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = Str::squish(HtmlToText::convert($value));

        return $text === '' ? null : Str::limit($text, 250, '…');
    }

    /**
     * @param  array<mixed>  $posting
     * @return array{location: string|null, country: string|null}
     */
    private function place(array $posting): array
    {
        $places = $this->list($posting['jobLocation'] ?? null);
        $names = [];
        $countries = [];

        foreach ($places as $place) {
            $address = is_array($place) ? ($place['address'] ?? $place['name'] ?? null) : $place;

            if (! is_array($address)) {
                $names[] = $this->text($address);

                continue;
            }

            $country = $this->text($address['addressCountry'] ?? null);
            $isCode = $country !== null && preg_match('/^[a-z]{2}$/i', $country);
            $countries[] = $isCode ? strtoupper($country) : null;

            $names[] = implode(', ', array_unique(array_filter([
                $this->text($address['addressLocality'] ?? null),
                $this->text($address['addressRegion'] ?? null),
                $isCode ? null : $country,
            ])));
        }

        // A remote job says where people may live instead.
        if ($places === [] && $this->isRemote($posting)) {
            foreach ($this->list($posting['applicantLocationRequirements'] ?? null) as $area) {
                $names[] = $this->text($area);
            }
        }

        $location = implode(' · ', array_unique(array_filter($names)));
        $countries = array_values(array_unique($countries));

        return [
            'location' => $location === '' ? null : Str::limit($location, 250, '…'),
            'country' => count($countries) === 1 ? $countries[0] : null,
        ];
    }

    /**
     * @param  array<mixed>  $posting
     */
    private function isRemote(array $posting): bool
    {
        return in_array('TELECOMMUTE', $this->list($posting['jobLocationType'] ?? null), true);
    }

    private function contractType(mixed $types): ?string
    {
        foreach ($this->list($types) as $type) {
            $known = match (is_string($type) ? preg_replace('/[^A-Z]/', '', strtoupper($type)) : null) {
                'FULLTIME' => ContractType::FullTime,
                'PARTTIME' => ContractType::PartTime,
                'CONTRACTOR', 'CONTRACT' => ContractType::Contractor,
                'TEMPORARY' => ContractType::Temporary,
                'INTERN', 'INTERNSHIP' => ContractType::Internship,
                default => null,
            };

            if ($known !== null) {
                return $known->value;
            }
        }

        return null;
    }

    /**
     * Only a salary with its currency and period says anything.
     *
     * @return array{salary_min: float|null, salary_max: float|null, salary_currency: string|null, salary_period: string|null}
     */
    private function salary(mixed $salary): array
    {
        $salary = is_array($salary) ? $salary : [];
        $value = $salary['value'] ?? null;
        $range = is_array($value) ? $value : ['value' => $value];

        $currency = $salary['currency'] ?? $range['currency'] ?? null;
        $unit = $range['unitText'] ?? $salary['unitText'] ?? null;
        $period = is_string($unit) ? SalaryPeriod::tryFrom(strtolower($unit)) : null;
        $min = $this->amount($range['minValue'] ?? $range['value'] ?? null);
        $max = $this->amount($range['maxValue'] ?? $range['value'] ?? null);

        if (! is_string($currency) || ! preg_match('/^[A-Z]{3}$/', $currency) || $period === null
            || ($min ?? $max) === null || ($min !== null && $max !== null && $min > $max)) {
            return ['salary_min' => null, 'salary_max' => null, 'salary_currency' => null, 'salary_period' => null];
        }

        return ['salary_min' => $min, 'salary_max' => $max, 'salary_currency' => $currency, 'salary_period' => $period->value];
    }

    private function amount(mixed $value): ?float
    {
        return is_numeric($value) && $value > 0 && $value < 1e9 ? round((float) $value, 2) : null;
    }

    private function language(mixed $value): ?string
    {
        $value = is_array($value) ? ($value['alternateName'] ?? null) : $value;

        return is_string($value) && preg_match('/^([a-z]{2})(-|_|$)/i', $value, $match) ? strtolower($match[1]) : null;
    }

    /**
     * An instant in UTC. A date without a time or timezone is one in Lisbon.
     */
    private function instant(mixed $value, bool $endOfDay = false): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d\d-\d\d/', $value)) {
            return null;
        }

        try {
            $date = Date::parse($value, 'Europe/Lisbon');
        } catch (Exception) {
            return null;
        }

        if ($endOfDay && strlen(trim($value)) === 10) {
            $date = $date->endOfDay();
        }

        return $date->year >= 2000 && $date->year < 2100 ? $date->utc()->toIso8601ZuluString() : null;
    }

    /**
     * JSON-LD gives one thing or a list of them.
     *
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        return match (true) {
            $value === null => [],
            is_array($value) && array_is_list($value) => $value,
            default => [$value],
        };
    }
}
