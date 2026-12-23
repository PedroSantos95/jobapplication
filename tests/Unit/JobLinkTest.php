<?php

namespace Tests\Unit;

use App\Support\JobLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JobLinkTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function samePage(): array
    {
        return [
            'scheme, www and slash' => ['http://WWW.Empresa.example/vagas/1/', 'https://empresa.example/vagas/1'],
            'default port' => ['https://empresa.example:443/vagas/1', 'https://empresa.example/vagas/1'],
            'tracking and fragment' => ['https://empresa.example/vagas?id=1&utm_source=x&gclid=2#topo', 'https://empresa.example/vagas?id=1'],
            'parameter order' => ['https://empresa.example/vagas?b=2&a=1', 'https://empresa.example/vagas?a=1&b=2'],
            'LinkedIn slug and country' => ['https://pt.linkedin.com/jobs/view/programadora-at-exemplo-4012345678?trk=abc', 'https://www.linkedin.com/jobs/view/4012345678/'],
            'LinkedIn search' => ['https://www.linkedin.com/jobs/search/?currentJobId=4012345678&keywords=php', 'https://www.linkedin.com/jobs/view/4012345678'],
        ];
    }

    #[DataProvider('samePage')]
    public function test_links_to_the_same_page_are_equal(string $one, string $two): void
    {
        $this->assertSame(JobLink::parse($two)?->normalized(), JobLink::parse($one)?->normalized());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function otherPage(): array
    {
        return [
            'path' => ['https://empresa.example/vagas/1', 'https://empresa.example/vagas/2'],
            'path case' => ['https://empresa.example/vagas/aB', 'https://empresa.example/vagas/Ab'],
            'parameter' => ['https://empresa.example/vagas?id=1', 'https://empresa.example/vagas?id=2'],
            'page in the fragment' => ['https://empresa.example/#/vagas/1', 'https://empresa.example/#/vagas/2'],
            'LinkedIn job' => ['https://www.linkedin.com/jobs/view/1', 'https://www.linkedin.com/jobs/view/2'],
        ];
    }

    #[DataProvider('otherPage')]
    public function test_links_to_other_pages_differ(string $one, string $two): void
    {
        $this->assertNotSame(JobLink::parse($two)?->normalized(), JobLink::parse($one)?->normalized());
    }

    public function test_links_that_cannot_be_kept_are_refused(): void
    {
        foreach ([
            '', 'texto', 'empresa.example/vaga', '//empresa.example', 'javascript:alert(1)', 'data:text/html,x',
            'file:///etc/passwd', 'ftp://empresa.example', 'https://', 'https://ana:segredo@empresa.example',
            'https://empresa.example\\@127.0.0.1/', "https://empresa.example/\r\nX: 1", 'https://[::1]/',
            'https://empresa.example:99999/', 'https://empresa.example/'.str_repeat('a', 2048),
        ] as $link) {
            $this->assertNull(JobLink::parse($link), $link);
        }
    }

    public function test_only_linkedin_is_linkedin(): void
    {
        foreach (['https://linkedin.com/jobs', 'https://PT.LinkedIn.com./jobs', 'https://lnkd.in/abc'] as $link) {
            $this->assertTrue(JobLink::parse($link)?->isLinkedIn(), $link);
        }

        foreach (['https://notlinkedin.com', 'https://linkedin.com.example.com', 'https://example.com/linkedin.com'] as $link) {
            $this->assertFalse(JobLink::parse($link)?->isLinkedIn(), $link);
        }
    }
}
