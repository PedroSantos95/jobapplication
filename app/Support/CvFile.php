<?php

namespace App\Support;

use App\Exceptions\UnreadableCv;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * An uploaded CV. What it is comes from its content, never from its name.
 *
 * A made-up file can keep a parser busy for ever or fill the memory, so
 * CvReader runs in a process of its own with limits.
 */
class CvFile
{
    /** Older Office files, and new ones with a password, start like this. */
    private const string OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /**
     * @param  'pdf'|'docx'  $type
     */
    private function __construct(private string $path, public readonly string $type) {}

    /**
     * @throws UnreadableCv
     */
    public static function open(string $path): self
    {
        $content = (string) file_get_contents($path);

        if (str_contains(substr($content, 0, 1024), '%PDF-')) {
            return new self($path, 'pdf');
        }

        if (str_starts_with($content, self::OLE)) {
            $protected = str_contains($content, mb_convert_encoding('EncryptedPackage', 'UTF-16LE', 'UTF-8'));

            throw new UnreadableCv($protected ? 'protected' : 'type');
        }

        if (! str_starts_with($content, "PK\x03\x04")) {
            throw new UnreadableCv('type');
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableCv('damaged');
        }

        $isWord = CvReader::wordDocument($zip) !== null;
        $zip->close();

        return $isWord ? new self($path, 'docx') : throw new UnreadableCv('type');
    }

    /**
     * @throws UnreadableCv
     */
    public function text(): string
    {
        $process = new Process([
            (new PhpExecutableFinder)->find(false) ?: PHP_BINARY,
            // The standard output is only for the answer. A warning there would spoil it.
            '-d', 'display_errors=stderr',
            '-d', 'memory_limit='.config('career_import.read_memory'),
            base_path('artisan'), 'career-import:read', $this->path, $this->type,
        ], base_path(), timeout: (float) config('career_import.read_seconds'));

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new UnreadableCv('too_complex');
        }

        $answer = json_decode($process->getOutput(), true);

        if (is_array($answer) && is_string($answer['text'] ?? null)) {
            return $answer['text'];
        }

        if (is_array($answer) && in_array($answer['reason'] ?? null, ['damaged', 'protected', 'image', 'too_many_pages', 'too_long'], true)) {
            throw new UnreadableCv($answer['reason']);
        }

        // Without what it printed, which may quote the CV.
        Log::warning('The process that reads a CV ended without an answer.', ['exit_code' => $process->getExitCode()]);

        throw new UnreadableCv('damaged');
    }
}
