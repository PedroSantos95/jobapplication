<?php

namespace Tests\Feature;

use App\Exceptions\UnreadableJobPage;
use App\Support\HostResolver;
use App\Support\JobLink;
use App\Support\JobPageReader;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class JobPageReaderTest extends TestCase
{
    private const string PUBLIC_IP = '93.184.215.14';

    /** @var array<string, list<string>> */
    private array $dns = ['empresa.example' => [self::PUBLIC_IP]];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->mock(HostResolver::class)->shouldReceive('resolve')
            ->andReturnUsing(fn (string $host) => $this->dns[$host] ?? []);
    }

    public function test_structured_data_becomes_the_fields_of_a_job(): void
    {
        $this->fakePage($this->fixture('structured'));

        $this->assertSame([
            'title' => 'Programadora Laravel & Vue',
            'company' => 'Empresa Exemplo',
            'location' => 'Lisboa',
            'country' => 'PT',
            'work_mode' => null,
            'contract_type' => 'full_time',
            'salary_min' => 30000.0,
            'salary_max' => 42000.0,
            'salary_currency' => 'EUR',
            'salary_period' => 'year',
            'language' => 'pt',
            'description' => "Procuramos uma programadora.\n\n• PHP\n• Vue\n\nEquipa em Lisboa.",
            // Days in Lisbon, stored in UTC.
            'published_at' => '2026-06-30T23:00:00Z',
            'expires_at' => '2026-07-31T22:59:59Z',
        ], $this->read());
    }

    public function test_a_remote_job_says_where_people_may_live(): void
    {
        $this->fakePosting([
            'jobLocationType' => 'TELECOMMUTE',
            'applicantLocationRequirements' => [['@type' => 'Country', 'name' => 'Portugal'], ['@type' => 'Country', 'name' => 'Espanha']],
        ]);

        $job = $this->read();

        $this->assertSame('remote', $job['work_mode']);
        $this->assertSame('Portugal · Espanha', $job['location']);
    }

    public function test_odd_values_are_left_out(): void
    {
        $this->fakePosting([
            'title' => ['x' => 1], 'hiringOrganization' => 5, 'description' => null, 'datePosted' => 'ontem',
            'validThrough' => '2026-99-99', 'employmentType' => 'OTHER', 'jobLocation' => [null, 3],
            'baseSalary' => ['value' => ['minValue' => 5, 'maxValue' => 1, 'unitText' => 'YEAR'], 'currency' => 'EUR'],
        ]);

        $this->assertSame([], array_filter($this->read(), fn ($value) => $value !== null));
    }

    public function test_line_breaks_inside_the_json_are_accepted(): void
    {
        $this->fakePage("<script type='application/ld+json'>{\"@type\":\"JobPosting\",\"title\":\"Uma\nvaga\"}</script>");

        $this->assertSame('Uma vaga', $this->read()['title']);
    }

    public function test_the_charset_of_the_answer_is_respected(): void
    {
        $page = mb_convert_encoding('<script type="application/ld+json">{"@type":"JobPosting","title":"Programação"}</script>', 'ISO-8859-1', 'UTF-8');
        $this->fakePage($page, ['Content-Type' => 'text/html; charset=ISO-8859-1']);

        $this->assertSame('Programação', $this->read()['title']);
    }

    public function test_from_a_list_only_the_job_of_the_link_is_read(): void
    {
        $list = fn (string $path) => '<script type="application/ld+json">'.json_encode([
            ['@type' => 'JobPosting', 'title' => 'Outra', 'url' => 'https://empresa.example/outra'],
            ['@type' => 'JobPosting', 'title' => 'Esta', 'url' => "https://empresa.example/{$path}"],
        ]).'</script>';

        Http::fake(['empresa.example/vaga' => $this->page($list('vaga')), 'empresa.example/lista' => $this->page($list('vaga'))]);

        $this->assertSame('Esta', $this->read()['title']);
        $this->assertUnreadable('https://empresa.example/lista', 'jobs.read_failed');
    }

    public function test_the_connection_goes_to_the_checked_address(): void
    {
        $seen = [];
        Http::fake(function ($request, array $options) use (&$seen) {
            $seen = $options;

            return $this->page($this->fixture('structured'));
        });

        $this->read();

        $this->assertSame(['empresa.example:443:'.self::PUBLIC_IP], $seen['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($seen['allow_redirects']);
        $this->assertSame('', $seen['proxy']);
        $this->assertLessThanOrEqual(12, $seen['timeout']);
        $this->assertSame(1, $seen['progress'](0, 4_000_000));
        $this->assertSame(0, $seen['progress'](0, 1000));
    }

    /**
     * @return array<string, array{string, 1?: list<string>}>
     */
    public static function privateLinks(): array
    {
        return [
            'localhost' => ['http://localhost/vaga', ['127.0.0.1']],
            'loopback' => ['http://127.0.0.1/vaga'],
            'loopback, short' => ['http://127.1/vaga'],
            'loopback, number' => ['http://2130706433/vaga'],
            'loopback, hexadecimal' => ['http://0x7f.0.0.1/vaga'],
            'private 10' => ['http://10.0.0.5/vaga'],
            'private 172' => ['http://172.16.0.5/vaga'],
            'private 192' => ['http://192.168.1.1/vaga'],
            'cloud metadata' => ['http://169.254.169.254/latest'],
            'carrier network' => ['http://100.64.0.1/vaga'],
            'zero' => ['http://0.0.0.0/vaga'],
            'multicast' => ['http://224.0.0.1/vaga'],
            'name with a private address' => ['https://interno.example/vaga', ['192.168.1.1']],
            'name with one private address of two' => ['https://interno.example/vaga', [self::PUBLIC_IP, '10.0.0.1']],
            'other port' => ['https://empresa.example:8080/vaga', [self::PUBLIC_IP]],
        ];
    }

    /**
     * @param  list<string>  $addresses
     */
    #[DataProvider('privateLinks')]
    public function test_links_outside_the_public_web_are_never_opened(string $link, array $addresses = []): void
    {
        Http::fake();
        $this->dns[(string) parse_url($link, PHP_URL_HOST)] = $addresses;

        $this->assertUnreadable($link, 'jobs.read_refused');
        Http::assertNothingSent();
    }

    /**
     * @param  list<string>  $addresses
     */
    #[DataProvider('privateLinks')]
    public function test_a_redirect_outside_the_public_web_is_not_followed(string $link, array $addresses = []): void
    {
        Http::fake(['https://empresa.example/vaga' => Http::response('', 302, ['Location' => $link])]);
        $this->dns[(string) parse_url($link, PHP_URL_HOST)] = $addresses;

        $this->assertUnreadable('https://empresa.example/vaga', 'jobs.read_refused');
        Http::assertSentCount(1);
    }

    public function test_other_schemes_in_a_redirect_are_refused(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'file:///etc/passwd'])]);

        $this->assertUnreadable('https://empresa.example/vaga', 'jobs.read_refused');
    }

    public function test_public_redirects_are_followed_and_checked(): void
    {
        $this->dns['nova.example'] = ['1.1.1.1'];
        Http::fake([
            'https://empresa.example/vaga' => Http::response('', 301, ['Location' => '/nova']),
            'https://empresa.example/nova' => Http::response('', 302, ['Location' => 'https://nova.example/vaga']),
            'https://nova.example/vaga' => $this->page($this->fixture('structured')),
        ]);

        $this->assertSame('Empresa Exemplo', $this->read()['company']);
    }

    public function test_redirects_end(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => '/vaga'])]);

        $this->assertUnreadable('https://empresa.example/vaga', 'jobs.read_failed');
        Http::assertSentCount(6);
    }

    public function test_linkedin_is_never_opened_not_even_after_a_redirect(): void
    {
        Http::fake(['https://empresa.example/vaga' => Http::response('', 302, ['Location' => 'https://www.linkedin.com/jobs/view/1'])]);

        $this->assertUnreadable('https://www.linkedin.com/jobs/view/1', 'jobs.read_linkedin');
        Http::assertNothingSent();
        $this->assertUnreadable('https://empresa.example/vaga', 'jobs.read_linkedin');
        Http::assertSentCount(1);
    }

    public function test_pages_without_a_job_are_explained(): void
    {
        foreach ([
            'no structured data' => $this->page($this->fixture('plain')),
            'broken data' => $this->page('<script type="application/ld+json">{"@type":"JobPosting",</script>'),
            'empty' => $this->page(''),
            'not found' => Http::response($this->fixture('structured'), 404, ['Content-Type' => 'text/html']),
            'not HTML' => Http::response($this->fixture('structured'), 200, ['Content-Type' => 'application/pdf']),
            'compressed' => $this->page($this->fixture('structured'), ['Content-Encoding' => 'gzip']),
            'too big' => $this->page($this->fixture('structured').str_repeat(' ', 3 * 1024 * 1024)),
            'no answer' => Http::failedConnection(),
        ] as $case => $answer) {
            Http::swap(new Factory);
            Http::fake(['*' => $answer]);

            $this->assertUnreadable('https://empresa.example/vaga', 'jobs.read_failed', $case);
        }
    }

    public function test_an_unknown_host_is_explained(): void
    {
        $this->assertUnreadable('https://nao-existe.example/vaga', 'jobs.read_failed');
    }

    private function assertUnreadable(string $link, string $key, string $case = ''): void
    {
        try {
            $this->read($link);
        } catch (UnreadableJobPage $exception) {
            $this->assertSame(__($key), $exception->getMessage(), $case);

            return;
        }

        $this->fail("The page was read: {$link} {$case}");
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $link = 'https://empresa.example/vaga'): array
    {
        return app(JobPageReader::class)->read(JobLink::parse($link) ?? $this->fail("Not a link: {$link}"));
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/job-pages/{$name}.html"));
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function page(string $html, array $headers = []): mixed
    {
        return Http::response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', ...$headers]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function fakePage(string $html, array $headers = []): void
    {
        Http::fake(['https://empresa.example/vaga' => $this->page($html, $headers)]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fakePosting(array $data): void
    {
        $this->fakePage('<script type="application/ld+json">'.json_encode(['@type' => 'JobPosting', ...$data]).'</script>');
    }
}
