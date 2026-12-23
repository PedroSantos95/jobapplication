<?php

namespace App\Support;

use App\Exceptions\UnreadableCv;
use PrinsFrank\PdfParser\Exception\AuthenticationFailedException;
use PrinsFrank\PdfParser\Exception\NotImplementedException;
use PrinsFrank\PdfParser\PdfParser;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * Takes the text out of a CV. The file is untrusted: call it only through
 * CvFile, which limits its time and memory.
 */
class CvReader
{
    private const string WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** A file with less than this is a picture of a CV. */
    private const int MIN_LETTERS = 50;

    /**
     * @param  'pdf'|'docx'  $type
     *
     * @throws UnreadableCv
     */
    public function read(string $path, string $type): string
    {
        try {
            $text = self::clean($type === 'pdf' ? $this->pdf($path) : $this->docx($path));
        } catch (UnreadableCv $exception) {
            throw $exception;
        } catch (AuthenticationFailedException) {
            throw new UnreadableCv('protected');
        } catch (Throwable) {
            throw new UnreadableCv('damaged');
        }

        if (preg_match_all('/\p{L}/u', $text) < self::MIN_LETTERS) {
            throw new UnreadableCv('image');
        }

        if (mb_strlen($text) > (int) config('career_import.max_characters')) {
            throw new UnreadableCv('too_long');
        }

        return $text;
    }

    /**
     * Plain text without what cannot be seen or would not survive JSON.
     */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\f", "\v"], "\n", $text);
        $text = (string) preg_replace('/[^\P{C}\n\t]/u', '', $text);
        $text = (string) preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /**
     * The main part of a Word file, or null when it is another kind of zip.
     */
    public static function wordDocument(ZipArchive $zip): ?string
    {
        $types = $zip->getFromName('[Content_Types].xml', 1024 * 1024);

        if ($types === false || ! preg_match('~<(?:\w+:)?Override\b[^>]*wordprocessingml\.document\.main\+xml[^>]*>~', $types, $override)) {
            return null;
        }

        return preg_match('~PartName="/([^"]+)"~', $override[0], $part) ? $part[1] : null;
    }

    private function pdf(string $path): string
    {
        try {
            $document = (new PdfParser)->parseFile($path);
        } catch (NotImplementedException $exception) {
            // An encryption it does not know.
            throw new UnreadableCv(str_contains((string) file_get_contents($path), '/Encrypt') ? 'protected' : 'damaged');
        }

        if ($document->getNumberOfPages() > (int) config('career_import.max_pages')) {
            throw new UnreadableCv('too_many_pages');
        }

        return $document->getText("\n\n");
    }

    private function docx(string $path): string
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableCv('damaged');
        }

        $main = (string) self::wordDocument($zip);
        $folder = str_contains($main, '/') ? dirname($main).'/' : '';
        $headers = $footers = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            if (preg_match('~^'.preg_quote($folder, '~').'(header|footer)\d*\.xml$~', $name, $match)) {
                $match[1] === 'header' ? $headers[] = $name : $footers[] = $name;
            }
        }

        $left = (int) config('career_import.max_unpacked_bytes');
        $texts = [];

        // Contacts are often in the header.
        foreach ([...$headers, $main, ...$footers] as $name) {
            $xml = $this->unpack($zip, $name, $left);
            $left -= strlen($xml);
            $texts[] = $this->wordText($xml);
        }

        $zip->close();

        return implode("\n\n", $texts);
    }

    /**
     * Counts what really comes out, because the size in the zip can lie.
     */
    private function unpack(ZipArchive $zip, string $name, int $limit): string
    {
        $encryption = $zip->statName($name)['encryption_method'] ?? ZipArchive::EM_NONE;

        if ($encryption !== ZipArchive::EM_NONE) {
            throw new UnreadableCv('protected');
        }

        $stream = $zip->getStream($name) ?: throw new UnreadableCv('damaged');
        $content = (string) stream_get_contents($stream, $limit + 1);
        fclose($stream);

        return strlen($content) <= $limit ? $content : throw new UnreadableCv('too_long');
    }

    private function wordText(string $xml): string
    {
        // A Word file has no document type. One that does may abuse entities.
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new UnreadableCv('damaged');
        }

        $previous = libxml_use_internal_errors(true);
        $reader = XMLReader::fromString($xml, null, LIBXML_NONET);
        $text = '';

        try {
            $more = $reader->read();

            while ($more) {
                $isWord = $reader->namespaceURI === self::WORD;

                // The same text box again, for old versions of Word.
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Fallback') {
                    $more = $reader->next();

                    continue;
                }

                if ($isWord && $reader->nodeType === XMLReader::ELEMENT) {
                    $text .= match ($reader->localName) {
                        't' => $reader->readString(),
                        'tab' => "\t",
                        'br', 'cr' => "\n",
                        'noBreakHyphen' => '-',
                        default => '',
                    };
                } elseif ($isWord && $reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'p') {
                    $text .= "\n";
                }

                $more = $reader->read();
            }

            return libxml_get_last_error() === false ? $text : throw new UnreadableCv('damaged');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
