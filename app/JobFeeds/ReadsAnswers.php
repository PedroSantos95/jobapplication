<?php

namespace App\JobFeeds;

use App\Enums\SalaryPeriod;
use App\Support\HtmlToText;
use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * What readers share to take values out of an untrusted answer. What does not
 * fit is left out.
 */
trait ReadsAnswers
{
    protected function line(mixed $value): ?string
    {
        return is_string($value) ? Str::limit(Str::squish(HtmlToText::convert($value)), 250, '…') : null;
    }

    /**
     * Only a salary with its currency and period says anything.
     *
     * @return array{salary_min?: float|null, salary_max?: float|null, salary_currency?: string, salary_period?: string}
     */
    protected function salaryRange(mixed $min, mixed $max, mixed $currency, ?SalaryPeriod $period): array
    {
        $amount = fn (mixed $value) => is_numeric($value) && $value > 0 && $value < 1e9 ? round((float) $value, 2) : null;
        $min = $amount($min);
        $max = $amount($max);

        if (($min ?? $max) === null || ($min !== null && $max !== null && $min > $max)
            || $period === null || ! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return [];
        }

        return ['salary_min' => $min, 'salary_max' => $max, 'salary_currency' => $currency, 'salary_period' => $period->value];
    }

    /** A time without a timezone is taken as one in Lisbon. */
    protected function instant(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^20\d\d-\d\d-\d\d/', $value)) {
            return null;
        }

        try {
            return Date::parse($value, 'Europe/Lisbon')->utc()->toIso8601ZuluString();
        } catch (Exception) {
            return null;
        }
    }

    /** In seconds or as a date. */
    protected function retryAfter(Response $response): ?int
    {
        $value = $response->header('Retry-After');

        if (ctype_digit($value)) {
            return (int) min((float) $value, 86400);
        }

        $time = $value === '' ? false : strtotime($value);

        return $time === false ? null : max(0, min($time - now()->getTimestamp(), 86400));
    }
}
