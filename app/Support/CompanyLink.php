<?php

namespace App\Support;

use App\Enums\JobSource;

/**
 * The page of a company at Greenhouse, Lever or Ashby. Only the service and
 * the name of the company there are taken from a pasted address, which is
 * never opened.
 */
final readonly class CompanyLink
{
    /** Starts the board of a company in Lever's European service. */
    public const string EU = 'eu/';

    private const array HOSTS = [
        'boards.greenhouse.io' => JobSource::Greenhouse,
        'job-boards.greenhouse.io' => JobSource::Greenhouse,
        'boards.eu.greenhouse.io' => JobSource::Greenhouse,
        'job-boards.eu.greenhouse.io' => JobSource::Greenhouse,
        'jobs.lever.co' => JobSource::Lever,
        'jobs.eu.lever.co' => JobSource::Lever,
        'jobs.ashbyhq.com' => JobSource::Ashby,
    ];

    private function __construct(
        public JobSource $source,
        /** The name of the company at the service, as in the address. */
        public string $board,
    ) {}

    /**
     * Null when it is not the page of a company in one of the services.
     */
    public static function parse(string $address): ?self
    {
        $address = trim($address);
        $link = JobLink::parse(preg_match('~^[a-z][a-z0-9+.-]*://~i', $address) ? $address : "https://{$address}");
        $source = $link === null ? null : self::HOSTS[$link->host()] ?? null;

        if ($link === null || $source === null || $link->uri->getPort() !== null) {
            return null;
        }

        $board = explode('/', ltrim($link->uri->getPath(), '/'))[0];

        // The address of a page inside the company's own site.
        if ($source === JobSource::Greenhouse && $board === 'embed') {
            parse_str($link->uri->getQuery(), $query);
            $board = is_string($query['for'] ?? null) ? $query['for'] : '';
        }

        $board = rawurldecode($board);
        // Ashby takes names as companies write them.
        $allowed = $source === JobSource::Ashby ? '/^(?!\.+$)[\pL\pN][\pL\pN ._&+-]{0,99}$/u' : '/^[a-z0-9][a-z0-9_-]{0,99}$/iD';

        if (preg_match($allowed, $board) !== 1 || trim($board) !== $board) {
            return null;
        }

        return new self($source, ($link->host() === 'jobs.eu.lever.co' ? self::EU : '').$board);
    }

    /**
     * The same for every way to write the same company.
     */
    public function key(): string
    {
        return mb_strtolower($this->board);
    }
}
