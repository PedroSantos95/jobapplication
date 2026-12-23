<?php

namespace Tests\Fixtures;

use Illuminate\Http\UploadedFile;
use RuntimeException;
use ZipArchive;

/**
 * Made-up CVs. The PDFs in `cvs` were printed from a browser.
 */
class CvFiles
{
    public const string TEXT = 'Ana Exemplo, ana@example.com. Programadora na Empresa Um desde 03/2021. Escreveu testes automáticos.';

    public static function pdf(string $name): UploadedFile
    {
        return self::upload("{$name}.pdf", (string) file_get_contents(__DIR__."/cvs/{$name}.pdf"));
    }

    public static function upload(string $name, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /**
     * @param  string  $body  What goes inside `<w:body>`
     * @param  array<string, string>  $more  Other files of the zip
     */
    public static function docx(string $body, array $more = [], ?string $password = null): UploadedFile
    {
        $word = fn (string $tag, string $inside) => '<?xml version="1.0" encoding="UTF-8"?><w:'.$tag.' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">'.$inside.'</w:'.$tag.'>';

        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            'word/document.xml' => $word('document', "<w:body>{$body}</w:body>"),
            'word/header1.xml' => $word('hdr', self::paragraph('Cabeçalho: ana@example.com')),
            ...$more,
        ], $password);
    }

    /**
     * @param  array<string, string>  $files
     */
    public static function zip(array $files, ?string $password = null): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cv');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);

            if ($password !== null && $name !== '[Content_Types].xml') {
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
            }
        }

        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return self::upload('cv.docx', $content);
    }

    public static function paragraph(string $text): string
    {
        return '<w:p><w:r><w:t>'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p>';
    }

    /**
     * A PDF written by hand, with one line of text on each page.
     *
     * @param  bool  $locked  Encrypted with a password nobody knows
     */
    public static function handmadePdf(int $pages = 1, bool $locked = false): UploadedFile
    {
        $line = 'BT /F1 12 Tf 50 700 Td ('.preg_replace('/[^\x20-\x7E]|[()]/', '', self::TEXT).') Tj ET';
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Count '.$pages.' /Kids ['.implode(' ', array_map(fn (int $page) => (4 + $page * 2).' 0 R', range(1, $pages))).'] >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Filter /Standard /V 1 /R 2 /Length 40 /P -4 /O <'.str_repeat('41', 32).'> /U <'.str_repeat('42', 32).'> >>',
        ];

        foreach (range(1, $pages) as $page) {
            $id = 4 + $page * 2;
            $objects[$id - 1] = '<< /Length '.strlen($line)." >>\nstream\n{$line}\nendstream";
            $objects[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($id - 1).' 0 R >>';
        }

        $pdf = "%PDF-1.4\n";
        $table = "0000000000 65535 f \n";

        foreach ($objects as $id => $object) {
            $table .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "{$id} 0 obj\n{$object}\nendobj\n";
        }

        $size = count($objects) + 1;
        $start = strlen($pdf);
        $lock = $locked ? ' /Encrypt 4 0 R /ID [<'.str_repeat('43', 16).'> <'.str_repeat('43', 16).'>]' : '';

        return self::upload('cv.pdf', $pdf."xref\n0 {$size}\n{$table}trailer\n<< /Size {$size} /Root 1 0 R{$lock} >>\nstartxref\n{$start}\n%%EOF\n");
    }

    /**
     * How Office saves a file with a password, or before 2007.
     */
    public static function oldOffice(bool $locked): UploadedFile
    {
        $name = $locked ? 'EncryptedPackage' : 'WordDocument';

        return self::upload('cv.docx', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 1024).mb_convert_encoding($name, 'UTF-16LE', 'UTF-8'));
    }

    /**
     * An answer of the AI about the simple PDF. Give it other sections to
     * change it.
     *
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public static function answer(array $change = []): array
    {
        return [
            'contact' => ['name' => 'Ana Exemplo', 'email' => 'ana@example.com', 'phone' => '+351 210 000 000', 'location' => 'Lisboa', 'quote' => 'ana@example.com · +351 210 000 000 · Lisboa'],
            'summary' => ['text' => 'Programadora web com foco em Laravel e acessibilidade.', 'quote' => 'Programadora web com foco em Laravel e acessibilidade.'],
            'experiences' => [
                ['role' => 'Programadora sénior', 'employer' => 'Empresa Um', 'location' => 'Lisboa', 'start' => '2021-03', 'end' => null, 'quote' => "Programadora sénior — Empresa Um, Lisboa\n03/2021 – atualmente", 'achievements' => [
                    ['text' => 'Reduziu o tempo de resposta da API em 40 por cento.', 'quote' => 'Reduziu o tempo de resposta da API em 40 por cento.'],
                    ['text' => 'Orientou duas pessoas estagiárias.', 'quote' => 'Orientou duas pessoas estagiárias.'],
                ]],
                ['role' => 'Programadora', 'employer' => 'Empresa Dois', 'location' => 'Porto', 'start' => '2018', 'end' => '2021', 'quote' => 'Programadora — Empresa Dois, Porto 2018 – 2021', 'achievements' => [
                    ['text' => 'Migrou a loja online para Vue.', 'quote' => 'Migrou a loja online para Vue.'],
                ]],
            ],
            'education' => [['qualification' => 'Licenciatura em Informática', 'institution' => 'Universidade Exemplo', 'start' => '2014-09', 'end' => '2017-07', 'description' => null, 'quote' => 'Licenciatura em Informática, Universidade Exemplo, 09/2014 – 07/2017']],
            'skills' => array_map(fn (string $name) => ['name' => $name, 'quote' => $name === 'Kubernetes' ? '' : 'PHP, Laravel, Vue, SQL'], ['PHP', 'Laravel', 'Vue', 'Kubernetes']),
            'languages' => [['name' => 'Português', 'level' => 'native', 'quote' => 'Português (nativo)'], ['name' => 'Inglês', 'level' => 'C1', 'quote' => 'Inglês (C1)']],
            'certifications' => [['name' => 'Certificado Exemplo de Testes', 'issuer' => 'Entidade Exemplo', 'issued' => '2023-05', 'expires' => null, 'url' => null, 'quote' => 'Certificado Exemplo de Testes, Entidade Exemplo, 05/2023']],
            'projects' => [],
            'links' => [['label' => 'Portefólio', 'url' => 'example.com/ana', 'quote' => 'https://example.com/ana']],
            'preferences' => null,
            ...$change,
        ];
    }

    /**
     * An answer with these sections only.
     *
     * @param  array<string, mixed>  $sections
     * @return array<string, mixed>
     */
    public static function only(array $sections): array
    {
        $empty = array_map(fn (mixed $section) => is_array($section) && array_is_list($section) ? [] : null, self::answer());
        array_diff_key($sections, $empty) === [] || throw new RuntimeException('Unknown section.');

        return [...$empty, ...$sections];
    }
}
