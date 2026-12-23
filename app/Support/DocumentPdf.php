<?php

namespace App\Support;

use App\Enums\ApplicationDocument;
use App\Enums\DraftLanguage;
use App\Models\ApplicationDraft;
use Carbon\CarbonImmutable;
use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * Turns one version of an application into an A4 PDF with selectable text in a
 * single column. It prints the content of the version and nothing else, so the
 * same version always gives the same bytes.
 *
 * dompdf was compared with mPDF. Both kept accents and the order of the text,
 * but mPDF wrote "office" with a ligature, which a system that searches for
 * words may not read, and its licence is GPL only.
 */
class DocumentPdf
{
    /** The design. Raise the number when the views in `documents` change. */
    public const string TEMPLATE = 'simple-1';

    public static function render(ApplicationDraft $draft, ApplicationDocument $document): string
    {
        $cache = storage_path('framework/cache/pdf');
        File::ensureDirectoryExists($cache);

        // Everything is escaped in the views. This also keeps the file from
        // opening an address, a local file or a script if something slips by.
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setAllowedProtocols([]);
        $options->setChroot($cache);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsFontSubsettingEnabled(true);
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontCache($cache);
        $options->setTempDir($cache);

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml(self::html($draft, $document), 'UTF-8');
        $pdf->render();

        $canvas = $pdf->getCanvas();

        if ($canvas instanceof CPDF) {
            // Otherwise the time and a random number would change every file.
            $time = $draft->created_at->utc()->format('\D\:YmdHis\Z');
            $canvas->get_cpdf()->fileIdentifier = md5($draft->contentHash().$document->value.self::TEMPLATE);
            $canvas->add_info('CreationDate', $time);
            $canvas->add_info('ModDate', $time);
        }

        return (string) $pdf->output();
    }

    public static function html(ApplicationDraft $draft, ApplicationDocument $document): string
    {
        $locale = self::locale($draft->language);
        $cv = $draft->content['cv'];

        return view("documents.{$document->value}", [
            'content' => $draft->content,
            'lang' => $draft->language === DraftLanguage::Portuguese ? 'pt-PT' : 'en-GB',
            'title' => self::text("type.{$document->value}", $locale).' - '.$cv['contact']['name'],
            'contact' => self::filled([$cv['contact']['email'], $cv['contact']['phone'] ?? null, $cv['contact']['location'] ?? null]),
            'text' => fn (string $key) => self::text($key, $locale),
            'period' => fn (array $entry) => self::period($entry, $locale),
            'month' => fn (string $month) => self::month($month, $locale),
            'details' => self::filled(...),
        ])->render();
    }

    /**
     * For example `Ana-Exemplo_CV_Empresa-Nova.pdf`.
     */
    public static function fileName(ApplicationDraft $draft, ApplicationDocument $document): string
    {
        $parts = array_map(self::safe(...), [
            $draft->content['cv']['contact']['name'],
            self::text("type.{$document->value}", self::locale($draft->language)),
            $draft->application->job_company,
        ]);

        return implode('_', self::filled($parts)).'.pdf';
    }

    /**
     * Letters without accents, digits and hyphens, and not too long for any
     * system.
     */
    private static function safe(string $text): string
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9]+/', '-', str($text)->ascii()->value());

        return trim(substr(trim($ascii, '-'), 0, 60), '-');
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function period(array $entry, string $locale): string
    {
        $start = $entry['start'] ?? null;
        $end = $entry['end'] ?? null;

        return match (true) {
            $start !== null => self::month($start, $locale).' – '.($end === null ? self::text('present', $locale) : self::month($end, $locale)),
            $end !== null => self::text('until', $locale, ['date' => self::month($end, $locale)]),
            default => '',
        };
    }

    /**
     * A stored month, `2021-03`, in words.
     */
    private static function month(string $month, string $locale): string
    {
        return CarbonImmutable::parse("{$month}-01", 'UTC')->settings(['locale' => $locale])->isoFormat(self::text('month', $locale));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, string $locale, array $replace = []): string
    {
        return (string) __("documents.{$key}", $replace, $locale);
    }

    private static function locale(DraftLanguage $language): string
    {
        return $language === DraftLanguage::Portuguese ? 'pt_PT' : 'en';
    }

    /**
     * @param  array<array-key, string|null>  $values
     * @return list<string>
     */
    private static function filled(array $values): array
    {
        return array_values(array_filter($values, fn (?string $value) => trim((string) $value) !== ''));
    }
}
