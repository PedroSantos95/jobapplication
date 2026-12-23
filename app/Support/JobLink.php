<?php

namespace App\Support;

use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;

/**
 * An http or https link to a job, taken apart and put together again, so every
 * check looks at the same address that is later opened.
 */
final readonly class JobLink
{
    private const int MAX_LENGTH = 2048;

    /** Query parameters that say where a visit came from, not which page it is. */
    private const string TRACKING = '/^(utm_[^=]*|gclid|fbclid|msclkid|mc_cid|mc_eid|trk|trackingId|refId)(=|$)/i';

    private function __construct(public Uri $uri) {}

    /**
     * Null when it is not a web address that can be kept.
     */
    public static function parse(string $link): ?self
    {
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $link)) {
            return null;
        }

        try {
            $uri = new Uri($link);
        } catch (MalformedUriException) {
            return null;
        }

        $host = rtrim(rawurldecode($uri->getHost()), '.');
        $host = $host === '' ? false : idn_to_ascii($host);

        if (! in_array($uri->getScheme(), ['http', 'https'], true)
            || $uri->getUserInfo() !== ''
            || $host === false
            || ! preg_match('/^[a-z0-9_]([a-z0-9_.-]*[a-z0-9_])?$/', $host)) {
            return null;
        }

        $uri = $uri->withHost($host);

        return strlen((string) $uri) <= self::MAX_LENGTH ? new self($uri) : null;
    }

    public function url(): string
    {
        return (string) $this->uri;
    }

    public function host(): string
    {
        return $this->uri->getHost();
    }

    public function isLinkedIn(): bool
    {
        return preg_match('/(^|\.)(linkedin\.com|lnkd\.in)$/', $this->host()) === 1;
    }

    /**
     * The number LinkedIn gives the job, when the link has it.
     */
    public function linkedInJobId(): ?string
    {
        if (! $this->isLinkedIn()) {
            return null;
        }

        if (preg_match('~/jobs/view/(?:[^/]*-)?(\d+)/?$~', $this->uri->getPath(), $match)
            || preg_match('/(?:^|&)currentJobId=(\d+)(?:&|$)/', $this->uri->getQuery(), $match)) {
            return $match[1];
        }

        return null;
    }

    /**
     * The same for links that open the same page. Used to compare, not to open.
     */
    public function normalized(): string
    {
        $jobId = $this->linkedInJobId();

        if ($jobId !== null) {
            return "https://linkedin.com/jobs/view/{$jobId}";
        }

        $query = array_filter(
            explode('&', $this->uri->getQuery()),
            fn (string $part) => $part !== '' && ! preg_match(self::TRACKING, $part),
        );
        sort($query);

        // Some job sites keep the page in the fragment, as in `#/jobs/1`.
        $fragment = $this->uri->getFragment();
        $port = $this->uri->getPort();

        return 'https://'
            .preg_replace('/^www\./', '', $this->host())
            .($port === null ? '' : ":{$port}")
            .rtrim($this->uri->getPath(), '/')
            .($query === [] ? '' : '?'.implode('&', $query))
            .(preg_match('~^!?/~', $fragment) ? "#{$fragment}" : '');
    }
}
