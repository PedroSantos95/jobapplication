<?php

namespace App\Support;

use App\Exceptions\UnreadableJobPage;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Opens a page from a link that a person gave, without letting the link reach
 * this server or its private network.
 *
 * Every hop is checked: the host is resolved, all its addresses must be
 * public, and the connection is made to those same addresses. LinkedIn is
 * never opened.
 */
class PublicPageFetcher
{
    private const int MAX_BYTES = 3 * 1024 * 1024;

    private const int MAX_SECONDS = 12;

    private const int MAX_REDIRECTS = 5;

    public function __construct(private HostResolver $resolver) {}

    /**
     * @return array{html: string, charset: string|null}
     *
     * @throws UnreadableJobPage
     */
    public function fetch(JobLink $link): array
    {
        $deadline = microtime(true) + self::MAX_SECONDS;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->request($link, $deadline - microtime(true));

            if (! $response->redirect()) {
                return $this->html($response);
            }

            $link = $this->target($link, $response->header('Location'));
        }

        throw UnreadableJobPage::failed();
    }

    private function request(JobLink $link, float $seconds): Response
    {
        if ($link->isLinkedIn()) {
            throw UnreadableJobPage::linkedIn();
        }

        $port = $link->uri->getPort() ?? ($link->uri->getScheme() === 'https' ? 443 : 80);

        if (! in_array($port, [80, 443], true)) {
            throw UnreadableJobPage::refused();
        }

        $addresses = $this->publicAddresses($link->host());

        if ($seconds <= 0) {
            throw UnreadableJobPage::failed();
        }

        try {
            return Http::withUserAgent('Mozilla/5.0 (compatible; JobPageReader/1.0)')
                ->accept('text/html,application/xhtml+xml')
                ->connectTimeout(min(5, $seconds))
                ->timeout($seconds)
                ->withOptions([
                    'allow_redirects' => false,
                    // A proxy would look the host up again.
                    'proxy' => '',
                    // No compression, so the size limit counts real bytes.
                    'decode_content' => false,
                    'progress' => fn (int $total, int $received): int => max($total, $received) > self::MAX_BYTES ? 1 : 0,
                    // Connect to the addresses checked above, whatever DNS says next.
                    'curl' => [CURLOPT_RESOLVE => [
                        sprintf('%s:%d:%s', $link->host(), $port, implode(',', $addresses)),
                    ]],
                ])
                ->get($link->url());
        } catch (HttpClientException) {
            throw UnreadableJobPage::failed();
        }
    }

    /**
     * @return non-empty-list<string>
     */
    private function publicAddresses(string $host): array
    {
        // `127.1` and `2130706433` are addresses too. Only accept the usual form.
        if (preg_match('/(^|\.)(\d+|0x[0-9a-f]*)$/', $host)) {
            $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : [];
        } else {
            $addresses = $this->resolver->resolve($host);

            if ($addresses === []) {
                throw UnreadableJobPage::failed();
            }
        }

        foreach ($addresses as $address) {
            $first = (int) $address;

            // From 224 on are multicast and reserved addresses.
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) || $first >= 224) {
                throw UnreadableJobPage::refused();
            }
        }

        return $addresses === [] ? throw UnreadableJobPage::refused() : $addresses;
    }

    private function target(JobLink $from, string $location): JobLink
    {
        try {
            $link = JobLink::parse((string) UriResolver::resolve($from->uri, new Uri($location)));
        } catch (InvalidArgumentException) {
            $link = null;
        }

        return $link ?? throw UnreadableJobPage::refused();
    }

    /**
     * @return array{html: string, charset: string|null}
     */
    private function html(Response $response): array
    {
        $type = $response->header('Content-Type');
        $html = $response->body();

        if (! $response->successful()
            || ! preg_match('~^\s*(text/html|application/xhtml\+xml)~i', $type)
            || ! in_array(strtolower($response->header('Content-Encoding')), ['', 'identity'], true)
            || strlen($html) > self::MAX_BYTES) {
            throw UnreadableJobPage::failed();
        }

        return [
            'html' => $html,
            'charset' => preg_match('/charset\s*=\s*"?([\w-]+)/i', $type, $match) ? $match[1] : null,
        ];
    }
}
