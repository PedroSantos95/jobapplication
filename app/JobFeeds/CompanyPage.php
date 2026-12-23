<?php

namespace App\JobFeeds;

use App\Enums\JobFeedProblem;
use App\Support\HtmlToText;
use App\Support\JobLink;
use App\Support\JobPlaces;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The public list of jobs of one company. Only its jobs in Portugal and the
 * remote ones are kept.
 */
abstract class CompanyPage implements JobFeedReader
{
    use ReadsAnswers;

    /** With the text of every advert the list of a large company is long. */
    private const int MAX_BYTES = 20 * 1024 * 1024;

    /**
     * @param  string  $board  As in CompanyLink
     * @param  string  $company  The name to give the jobs
     */
    public function __construct(protected readonly string $board, protected readonly string $company = '') {}

    public function isConfigured(): bool
    {
        return true;
    }

    /** The page people open, from the board and never from what was pasted. */
    abstract public function address(): string;

    /**
     * How the company is called. Most services do not say, and then it is
     * taken from the address.
     */
    public function name(): string|JobFeedRead
    {
        return Str::of($this->board)->afterLast('/')->replace(['-', '_'], ' ')->squish()->ucwords()->value();
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>|JobFeedRead
     */
    protected function get(string $url, array $query = []): array|JobFeedRead
    {
        try {
            $response = Http::timeout(20)->connectTimeout(5)->withoutRedirecting()->acceptJson()
                ->withOptions(['progress' => fn (int $total, int $received): int => max($total, $received) > self::MAX_BYTES ? 1 : 0])
                ->get($url, $query);
        } catch (ConnectionException) {
            return new JobFeedRead([], JobFeedProblem::Unreachable);
        }

        $data = $response->successful() ? $response->json() : null;

        $problem = match (true) {
            $response->tooManyRequests() => JobFeedProblem::RateLimited,
            $response->notFound() || $response->status() === 410 => JobFeedProblem::NotFound,
            in_array($response->status(), [400, 401, 403], true) => JobFeedProblem::Refused,
            ! $response->successful() => JobFeedProblem::Unreachable,
            ! is_array($data) => JobFeedProblem::Unreadable,
            default => null,
        };

        return $problem === null ? $data : new JobFeedRead([], $problem, $this->retryAfter($response));
    }

    /**
     * A part of an address.
     */
    protected function encoded(): string
    {
        return rawurlencode(Str::afterLast($this->board, '/'));
    }

    /**
     * The fields every service has.
     *
     * @return array<string, mixed>
     */
    protected function fields(mixed $title, mixed $url, string $fallbackUrl, string $html, JobPlaces $places): array
    {
        $link = is_string($url) ? JobLink::parse($url) : null;

        return [
            'title' => $this->line($title),
            'company' => $this->company,
            'url' => ($link ?? JobLink::parse($fallbackUrl))?->url(),
            'location' => $places->location,
            'country' => $places->country,
            'work_mode' => $places->mode?->value,
            'description' => mb_substr(HtmlToText::convert($html), 0, 50000),
        ];
    }
}
