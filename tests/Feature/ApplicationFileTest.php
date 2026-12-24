<?php

namespace Tests\Feature;

use App\Actions\ApplicationApprovals;
use App\Actions\ApplicationFiles;
use App\Enums\ApplicationDocument;
use App\Enums\DraftLanguage;
use App\Models\Application;
use App\Models\ApplicationDraft;
use App\Models\ApplicationFile;
use App\Models\CareerFact;
use App\Support\DocumentPdf;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\ApplicationTestCase;

class ApplicationFileTest extends ApplicationTestCase
{
    /**
     * @return array<string, array{string, string, list<string>, list<string>}>
     */
    public static function languages(): array
    {
        return [
            'Portuguese' => ['pt', 'Ana-Exemplo_CV_Empresa-Nova.pdf', [
                'Ana Exemplo', 'ana@example.com · +351 210 000 000 · Lisboa', 'https://example.com/ana', 'Resumo', 'Programadora de Laravel.',
                'Experiência profissional', 'Programadora', 'Empresa Um · março de 2021 – atualmente', 'Reduzi o tempo de resposta em 40%',
                'Estagiária', 'Empresa Dois · Porto · setembro de 2020 – fevereiro de 2021', 'Formação', 'Licenciatura em Informática',
                'Universidade Exemplo · até julho de 2020', 'Competências', 'PHP', 'Línguas', 'Inglês (C1, avançado)',
            ], ['Work experience', 'Projetos', 'Certificações']],
            'English' => ['en', 'Ana-Exemplo_CV_Empresa-Nova.pdf', [
                'Summary', 'Work experience', 'Empresa Um · March 2021 – present', 'Empresa Dois · Porto · September 2020 – February 2021',
                'Education', 'Universidade Exemplo · until July 2020', 'Skills', 'Languages', '(C1, advanced)',
            ], ['Experiência', 'Formação', 'atualmente', 'março']],
        ];
    }

    /**
     * @param  list<string>  $expected  In this order
     * @param  list<string>  $absent
     */
    #[DataProvider('languages')]
    public function test_the_cv_is_an_a4_file_with_text_in_order_and_in_its_language(string $language, string $name, array $expected, array $absent): void
    {
        $application = $this->written($language);

        $response = $this->open($application, 'cv')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', "inline; filename={$name}")
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('/Subtype /Image', (string) $response->getContent());

        $pdf = (new Parser)->parseContent((string) $response->getContent());
        $this->assertCount(1, $pdf->getPages());
        $this->assertSame(['595', '841'], array_map(fn (mixed $size) => strtok((string) $size, '.'), array_slice($pdf->getPages()[0]->getDetails()['MediaBox'], 2)));
        $this->assertInOrder($expected, $this->text($response));

        foreach ($absent as $text) {
            $this->assertStringNotContainsString($text, $this->text($response));
        }
    }

    public function test_the_letter_is_a_separate_file(): void
    {
        $application = $this->written();

        $response = $this->open($application, 'letter', ['download' => 1])->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=Ana-Exemplo_Carta_Empresa-Nova.pdf');

        $this->assertInOrder([
            'Ana Exemplo', 'Exmos. Senhores,', 'Desde 2021 reduzi o tempo de resposta em 40%.', 'Gostava de conversar.',
            'Com os melhores cumprimentos,', 'Ana Exemplo',
        ], $this->text($response));
        $this->assertStringNotContainsString('Resumo', $this->text($response));

        $draft = $application->drafts()->firstOrFail();
        $draft->language = DraftLanguage::English;
        $this->assertSame('Ana-Exemplo_Cover-Letter_Empresa-Nova.pdf', DocumentPdf::fileName($draft, ApplicationDocument::Letter));
    }

    public function test_file_names_have_only_safe_characters(): void
    {
        $application = $this->written();
        $draft = $application->drafts()->firstOrFail();
        $draft->content = array_replace_recursive($draft->content, ['cv' => ['contact' => ['name' => "../João \"D'Ávila\"\r\nX: 1"]]]);
        $application->job_company = 'Ação & Filhos, Lda. / ..\\'.str_repeat('é', 200);
        $draft->setRelation('application', $application);

        $name = DocumentPdf::fileName($draft, ApplicationDocument::Cv);
        $this->assertMatchesRegularExpression('/^Joao-D-Avila-X-1_CV_Acao-Filhos-Lda-e+\.pdf$/', $name);
        $this->assertLessThan(140, strlen($name));

        $application->job_company = '///';
        $this->assertSame('Joao-D-Avila-X-1_CV.pdf', DocumentPdf::fileName($draft, ApplicationDocument::Cv));
    }

    public function test_html_and_remote_addresses_in_the_text_are_only_text(): void
    {
        $application = $this->written();
        $draft = $application->drafts()->firstOrFail();
        $attack = '<img src="http://127.0.0.1:9/x.png"><b>negrito</b><script>alert(1)</script>{{ 7*7 }}';
        $content = $draft->content;
        $content['cv']['summary'] = [['text' => $attack, 'fact_ids' => []]];
        $content['cv']['experiences'][0]['role'] = $attack;
        $content['letter']['greeting'] = $attack;
        $draft->content = $content;

        foreach (ApplicationDocument::cases() as $document) {
            $html = DocumentPdf::html($draft, $document);
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringNotContainsString('<script', $html);
            $text = $this->text(DocumentPdf::render($draft, $document));
            $this->assertStringContainsString('<b>negrito</b>', $text);
            $this->assertStringContainsString('{{ 7*7 }}', $text);
        }
    }

    public function test_a_long_cv_keeps_its_characters_and_does_not_split_titles_from_their_text(): void
    {
        $draft = $this->written()->drafts()->firstOrFail();
        $content = $draft->content;
        $entry = $content['cv']['experiences'][0];
        $line = 'Poupei 12 000 € por ano a «vovô», avó e coração, num office efficient flow.';
        $content['cv']['experiences'] = array_map(fn (int $i) => [
            ...$entry, 'role' => "Função {$i}", 'employer' => "Entidade {$i}", 'lines' => array_fill(0, 5, ['text' => "Linha {$i}. {$line}", 'fact_ids' => []]),
        ], range(1, 16));
        $content['cv']['links'][0]['url'] = 'https://example.com/'.str_repeat('caminho-longo', 20);
        $content['cv']['skills'][0]['name'] = str_repeat('Desoxirribonucleico', 12);
        $draft->content = $content;

        $pages = array_map(fn ($page) => $this->clean($page->getText()), (new Parser)->parseContent(DocumentPdf::render($draft, ApplicationDocument::Cv))->getPages());

        $this->assertGreaterThanOrEqual(3, count($pages));
        $all = implode(' ', $pages);
        $this->assertSame(80, substr_count($all, $line));
        $this->assertStringContainsString(str_repeat('Desoxirribonucleico', 12), str_replace(' ', '', $all));
        $this->assertStringContainsString($content['cv']['links'][0]['url'], str_replace(' ', '', $all));

        foreach (range(1, 16) as $i) {
            $page = array_values(array_filter($pages, fn (string $page) => preg_match("/Função {$i} /", $page) === 1));
            $this->assertCount(1, $page);
            $this->assertStringContainsString("Entidade {$i} · março de 2021 – atualmente Linha {$i}. {$line}", $page[0]);
            $this->assertSame(5, substr_count($page[0], "Linha {$i}."));
        }
    }

    public function test_an_entry_longer_than_a_page_goes_on_to_the_next(): void
    {
        $draft = $this->written()->drafts()->firstOrFail();
        $content = $draft->content;
        $content['cv']['experiences'][0]['lines'] = [
            ['text' => 'Primeira. '.str_repeat('Uma linha enorme. ', 440).'Fim da primeira.', 'fact_ids' => []],
            ...array_fill(0, 90, ['text' => 'Mais uma linha.', 'fact_ids' => []]),
        ];
        $draft->content = $content;

        $text = $this->text(DocumentPdf::render($draft, ApplicationDocument::Cv));

        $this->assertSame([440, 90], [substr_count($text, 'Uma linha enorme.'), substr_count($text, 'Mais uma linha.')]);
        $this->assertInOrder(['Empresa Um', 'Primeira.', 'Fim da primeira.', 'Mais uma linha.', 'Empresa Dois', 'Formação'], $text);
    }

    public function test_the_same_version_gives_the_same_bytes_at_any_time(): void
    {
        $draft = $this->written()->drafts()->firstOrFail();
        $first = DocumentPdf::render($draft, ApplicationDocument::Cv);
        $this->travel(3)->days();

        $this->assertSame(sha1($first), sha1(DocumentPdf::render($draft, ApplicationDocument::Cv)));
    }

    public function test_a_preview_is_not_stored_and_approval_stores_both_files(): void
    {
        $application = $this->written();
        $this->open($application, 'cv')->assertOk();
        $this->assertDatabaseEmpty('application_files');

        $this->approve($application);

        $this->assertDatabaseCount('application_files', 2);
        $draft = app(ApplicationApprovals::class)->approvedDraft($application);
        $this->assertNotNull($draft);
        $files = app(ApplicationFiles::class)->forApproved($draft);
        $this->assertDatabaseCount('application_files', 2);

        foreach ($files as $document => $file) {
            $this->assertSame([$draft->id, $this->user->id, DocumentPdf::TEMPLATE], [$file->application_draft_id, $file->user_id, $file->template]);
            $this->assertStringStartsWith('%PDF-', $file->contents());
            $this->assertSame($file->contents(), $this->open($application, $document)->assertOk()->getContent());
            $this->assertArrayNotHasKey('body', $file->toArray());
        }
    }

    public function test_stored_files_stay_as_they_are_after_later_versions_and_approvals(): void
    {
        $application = $this->written();
        $this->approve($application);
        $before = ApplicationFile::query()->orderBy('id')->get()->toBase()->map->getAttributes()->all();
        $this->assertNotSame([], $before);

        $this->delete(route('applications.reopen', $application));
        $this->travel(1)->days();
        $this->approve($application);
        $this->again($application);
        $this->finish($this->answer('Outra.'))->assertOk();
        $this->approve($application, 2);

        $this->assertDatabaseCount('application_files', 4);
        $this->assertSame($before, ApplicationFile::query()->orderBy('id')->limit(2)->get()->toBase()->map->getAttributes()->all());
        $this->assertStringContainsString('Programadora de Laravel.', $this->text($this->open($application, 'cv', version: 1)));
        $this->assertStringContainsString('Outra.', $this->text($this->open($application, 'cv', version: 2)));

        $this->expectException(LogicException::class);
        ApplicationFile::query()->firstOrFail()->update(['name' => 'outro.pdf']);
    }

    public function test_content_changed_outside_the_app_never_uses_the_old_file(): void
    {
        $application = $this->written();
        $this->approve($application);
        $draft = ApplicationDraft::query()->sole();
        $draft->update(['content' => array_replace_recursive($draft->content, ['letter' => ['greeting' => 'Alterado por fora,']])]);

        $this->assertStringContainsString('Alterado por fora,', $this->text($this->open($application, 'letter')));
        $this->approve($application);

        $this->assertDatabaseCount('application_files', 4);
        $this->assertStringContainsString('Alterado por fora,', $this->text(app(ApplicationFiles::class)->forApproved($draft->refresh())['letter']->contents()));
    }

    public function test_only_the_owner_can_open_the_files(): void
    {
        $application = $this->written();
        $this->open($application, 'cv', version: 2)->assertNotFound();
        $this->get("applications/{$application->id}/versions/1/email")->assertNotFound();
        $preview = route('applications.file', [$application, 1, 'cv']);

        foreach (['preview', 'approved'] as $state) {
            $this->actingAs($this->other)->get($preview)->assertNotFound();
            $this->assertSame(0, ApplicationFile::query()->count(), $state);
            $this->post(route('logout'));
            $this->get($preview)->assertRedirect(route('login'));

            $this->actingAs($this->user);
            $this->approve($application);
        }

        $this->assertDatabaseCount('application_files', 2);
        $this->deleteAccount($this->user);
        $this->assertDatabaseEmpty('application_files');
    }

    public function test_an_english_cv_uses_the_english_names_and_falls_back_to_the_original(): void
    {
        $this->addProfile();
        $this->giveEnglishNames();
        $this->link();
        $answer = $this->answer();
        $answer['cv']['certification_ids'] = [$this->ids['certified']];

        $this->prepare('en');
        $this->finish($answer)->assertOk();
        $application = Application::query()->sole();
        $draft = $application->drafts()->firstOrFail();
        $cv = $draft->content['cv'];

        $this->assertSame(['Software Developer', 'Estagiária'], array_column($cv['experiences'], 'role'));
        $this->assertSame('BSc in Computer Science', $cv['education'][0]['qualification']);
        $this->assertSame('Example Certificate', $cv['certifications'][0]['name']);
        $this->assertStringNotContainsString('_en"', (string) json_encode([$draft->content, $draft->facts]));
        $this->get(route('applications.show', $application))->assertInertia(fn ($page) => $page
            ->where('draft.content.cv.experiences.0.role', 'Software Developer')
            ->where('draft.checks.renamed', []));

        $text = $this->text($this->open($application, 'cv'));
        $this->assertInOrder(['Software Developer', 'Estagiária', 'BSc in Computer Science', 'Example Certificate'], $text);
        $this->assertStringNotContainsString('Licenciatura', $text);
    }

    public function test_a_portuguese_cv_ignores_the_english_names(): void
    {
        $this->addProfile();
        $this->giveEnglishNames();
        $this->link();
        $this->prepare();
        $application = Application::query()->sole();
        $this->assertStringNotContainsString('Software Developer', (string) json_encode($application->helperTask?->input));
        $this->finish($this->answer())->assertOk();

        $draft = $application->drafts()->firstOrFail();
        $this->assertSame('Programadora', $draft->content['cv']['experiences'][0]['role']);
        $this->assertStringNotContainsString('_en"', (string) json_encode([$draft->content, $draft->facts]));
    }

    public function test_adding_english_names_later_does_not_change_saved_versions(): void
    {
        $application = $this->written('en');
        $this->approve($application);
        $hash = $application->drafts()->firstOrFail()->contentHash();

        $this->giveEnglishNames();

        $this->assertSame($hash, $application->drafts()->firstOrFail()->contentHash());
        $this->assertNotNull(app(ApplicationApprovals::class)->approvedDraft($application));
        $this->assertStringNotContainsString('Software Developer', $this->text($this->open($application, 'cv')));

        $this->again($application, 'en');
        $this->finish($this->answer())->assertOk();
        $this->assertStringContainsString('Software Developer', $this->text($this->open($application, 'cv', version: 2)));
        $this->assertStringNotContainsString('Software Developer', $this->text($this->open($application, 'cv', version: 1)));
    }

    /**
     * Through the profile form, as the person does. One job has none.
     */
    private function giveEnglishNames(): void
    {
        foreach (['one' => ['role_en' => 'Software Developer'], 'two' => ['role_en' => '  '], 'degree' => ['qualification_en' => 'BSc in Computer Science']] as $name => $english) {
            $fact = CareerFact::query()->findOrFail($this->ids[$name]);
            $this->put(route('career-facts.update', $fact), [...$fact->data, ...$english])->assertSessionHasNoErrors();
        }

        $this->post(route('career-facts.store'), ['kind' => 'certification', 'name' => 'Certificado Exemplo', 'name_en' => 'Example Certificate'])->assertSessionHasNoErrors();
        $this->ids['certified'] = CareerFact::query()->where('kind', 'certification')->sole()->id;
    }

    private function written(string $language = 'pt'): Application
    {
        $this->getReady();
        $this->prepare($language);
        $this->finish($this->answer())->assertOk();

        return Application::query()->sole();
    }

    private function approve(Application $application, int $version = 1): void
    {
        $this->post(route('applications.approve', $application), ['version' => $version])->assertRedirect();
    }

    /**
     * @param  array<string, int>  $query
     */
    private function open(Application $application, string $document, array $query = [], int $version = 1): TestResponse
    {
        return $this->get(route('applications.file', [$application, $version, $document, ...$query]));
    }

    private function text(TestResponse|string $pdf): string
    {
        return $this->clean((new Parser)->parseContent(is_string($pdf) ? $pdf : (string) $pdf->getContent())->getText());
    }

    private function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertInOrder(array $expected, string $text): void
    {
        $from = 0;

        foreach ($expected as $part) {
            $at = strpos($text, $part, $from);
            $this->assertNotFalse($at, "«{$part}» is missing or out of order in: {$text}");
            $from = $at + strlen($part);
        }
    }
}
