<?php

namespace Tests\Feature;

use App\Exceptions\UnreadableCv;
use App\Support\CvFile;
use App\Support\CvReader;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\CvFiles;
use Tests\TestCase;

class CvFileTest extends TestCase
{
    public function test_it_reads_pdfs(): void
    {
        $text = $this->read(CvFiles::pdf('simple'));

        $this->assertStringContainsString("Programadora sénior — Empresa Um, Lisboa\n03/2021 – atualmente", $text);
        $this->assertStringContainsString('Português (nativo), Inglês (C1)', $text);

        $columns = $this->read(CvFiles::pdf('columns'));
        foreach (['Empresa Um, Lisboa, 03/2021 – atualmente', 'Laravel', 'Inglês (C1)', 'Universidade Exemplo'] as $piece) {
            $this->assertStringContainsString($piece, $columns);
        }

        $this->assertStringContainsString('Programadora na Empresa Um', $this->read(CvFiles::handmadePdf(2)));
    }

    public function test_it_reads_word_files_with_their_header_and_without_repeating_text_boxes(): void
    {
        $box = '<w:p><w:r><mc:AlternateContent><mc:Choice><w:t>Caixa</w:t></mc:Choice><mc:Fallback><w:t>Repetida</w:t></mc:Fallback></mc:AlternateContent></w:r></w:p>';
        $text = $this->read(CvFiles::docx(
            CvFiles::paragraph('Programadora & analista na Empresa Um')
            .'<w:p><w:r><w:t>PHP</w:t><w:tab/><w:t>Vue</w:t><w:br/><w:t>SQL</w:t></w:r><w:del><w:r><w:delText>Apagado</w:delText></w:r></w:del></w:p>'.$box,
        ));

        $this->assertStringStartsWith('Cabeçalho: ana@example.com', $text);
        $this->assertStringContainsString("Programadora & analista na Empresa Um\nPHP Vue\nSQL\nCaixa", $text);
        $this->assertStringNotContainsString('Repetida', $text);
        $this->assertStringNotContainsString('Apagado', $text);
    }

    public function test_the_content_and_not_the_name_says_what_a_file_is(): void
    {
        $file = CvFiles::upload('cv.docx', "%PDF-1.4\n");
        $this->assertSame('pdf', CvFile::open($file->getPathname())->type);
        $this->assertRefused('type', CvFiles::upload('cv.pdf', '<html><script>alert(1)</script></html>'));
    }

    /**
     * @return array<string, array{string, callable(): UploadedFile}>
     */
    public static function unreadable(): array
    {
        $long = CvFiles::paragraph(CvFiles::TEXT);

        return [
            'text file' => ['type', fn () => CvFiles::upload('cv.pdf', CvFiles::TEXT)],
            'empty file' => ['type', fn () => CvFiles::upload('cv.pdf', '')],
            'old Word file' => ['type', fn () => CvFiles::oldOffice(locked: false)],
            'another zip' => ['type', fn () => CvFiles::zip(['a.txt' => CvFiles::TEXT])],
            'Word file with a password' => ['protected', fn () => CvFiles::oldOffice(locked: true)],
            'zip with a password' => ['protected', fn () => CvFiles::docx($long, password: 'segredo')],
            'PDF with a password' => ['protected', fn () => CvFiles::handmadePdf(locked: true)],
            'image only' => ['image', fn () => CvFiles::pdf('image')],
            'cut PDF' => ['damaged', fn () => CvFiles::upload('cv.pdf', substr((string) CvFiles::pdf('simple')->getContent(), 0, 9000))],
            'cut Word file' => ['damaged', fn () => CvFiles::upload('cv.docx', substr((string) CvFiles::docx($long)->getContent(), 0, 300))],
            'broken XML' => ['damaged', fn () => CvFiles::docx('<w:p><w:t>'.CvFiles::TEXT)],
            'XML with entities' => ['damaged', fn () => CvFiles::docx('', ['word/document.xml' => '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;'.CvFiles::TEXT.'</x>'])],
            'too many pages' => ['too_many_pages', fn () => CvFiles::handmadePdf(31)],
            'too much text' => ['too_long', fn () => CvFiles::docx(str_repeat($long, 700))],
        ];
    }

    /**
     * @param  callable(): UploadedFile  $file
     */
    #[DataProvider('unreadable')]
    public function test_it_says_why_a_file_cannot_be_read(string $reason, callable $file): void
    {
        $this->assertRefused($reason, $file());
    }

    public function test_a_file_that_unpacks_to_too_much_is_stopped(): void
    {
        config(['career_import.max_unpacked_bytes' => 1000]);
        $file = CvFiles::docx(str_repeat(CvFiles::paragraph(CvFiles::TEXT), 100));

        $this->expectExceptionObject(new UnreadableCv('too_long'));
        (new CvReader)->read($file->getPathname(), 'docx');
    }

    public function test_a_file_that_takes_too_long_is_stopped(): void
    {
        config(['career_import.read_seconds' => 0.01]);

        $this->assertRefused('too_complex', CvFiles::pdf('simple'));
    }

    public function test_a_file_that_needs_too_much_memory_is_refused(): void
    {
        // PHP starts with 2 MB and ignores a limit below that.
        config(['career_import.read_memory' => '4M']);

        $this->assertRefused('damaged', CvFiles::pdf('simple'));
    }

    private function read(UploadedFile $file): string
    {
        return CvFile::open($file->getPathname())->text();
    }

    private function assertRefused(string $reason, UploadedFile $file): void
    {
        try {
            $this->read($file);
        } catch (UnreadableCv $exception) {
            $this->assertSame($reason, $exception->reason);

            return;
        }

        $this->fail('The file was read.');
    }
}
