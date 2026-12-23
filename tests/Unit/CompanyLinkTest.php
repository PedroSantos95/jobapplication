<?php

namespace Tests\Unit;

use App\Support\CompanyLink;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class CompanyLinkTest extends TestCase
{
    #[TestWith(['https://boards.greenhouse.io/exemplo', 'greenhouse', 'exemplo'])]
    #[TestWith([' job-boards.greenhouse.io/exemplo/jobs/123?gh_src=x ', 'greenhouse', 'exemplo'])]
    #[TestWith(['https://job-boards.eu.greenhouse.io/exemplo', 'greenhouse', 'exemplo'])]
    #[TestWith(['https://boards.greenhouse.io/embed/job_board?for=exemplo&b=x', 'greenhouse', 'exemplo'])]
    #[TestWith(['http://JOBS.lever.co/exemplo/', 'lever', 'exemplo'])]
    #[TestWith(['https://jobs.eu.lever.co/exemplo', 'lever', 'eu/exemplo'])]
    #[TestWith(['https://jobs.ashbyhq.com/Empresa%20Exemplo/abc', 'ashby', 'Empresa Exemplo'])]
    public function test_it_recognizes_the_company(string $address, string $source, string $board): void
    {
        $link = CompanyLink::parse($address);

        $this->assertSame([$source, $board], [$link?->source->value, $link?->board]);
    }

    #[TestWith(['https://exemplo.example/careers'])]
    #[TestWith(['https://boards.greenhouse.io.exemplo.example/exemplo'])]
    #[TestWith(['https://boards-greenhouse.io/exemplo'])]
    #[TestWith(['https://exemplo.example/boards.greenhouse.io/exemplo'])]
    #[TestWith(['https://boards.greenhouse.io@exemplo.example/exemplo'])]
    #[TestWith(['https://exemplo.example\@jobs.lever.co/exemplo'])]
    #[TestWith(['https://jobs.lever.co:8443/exemplo'])]
    #[TestWith(['ftp://jobs.lever.co/exemplo'])]
    #[TestWith(['https://jobs.lever.co'])]
    #[TestWith(['https://jobs.lever.co/%2e%2e'])]
    #[TestWith(['https://jobs.lever.co/a%2Fb'])]
    #[TestWith(['https://jobs.ashbyhq.com/..'])]
    #[TestWith(['https://jobs.ashbyhq.com/a%2F..%2Fb'])]
    #[TestWith(['https://jobs.ashbyhq.com/a%3Fb'])]
    #[TestWith(['https://boards.greenhouse.io/embed/job_board'])]
    #[TestWith(['https://boards.greenhouse.io/embed/job_board?for[]=x'])]
    #[TestWith(['https://www.greenhouse.io/exemplo'])]
    #[TestWith([''])]
    public function test_it_refuses_everything_else(string $address): void
    {
        $this->assertNull(CompanyLink::parse($address));
    }
}
