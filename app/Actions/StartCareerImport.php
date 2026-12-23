<?php

namespace App\Actions;

use App\Exceptions\UnreadableCv;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\ReadCv;
use App\Models\CareerImport;
use App\Support\CurrentUser;
use App\Support\CvFile;
use App\Support\CvReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Takes the text of a CV and asks the AI which facts it states. The profile
 * does not change: the answer becomes proposals.
 */
class StartCareerImport
{
    public function __construct(private HelperTaskQueue $queue, private CurrentUser $currentUser) {}

    /**
     * A file that cannot be read is not kept.
     *
     * @throws UnreadableCv
     */
    public function fromFile(UploadedFile $upload): CareerImport
    {
        $file = CvFile::open($upload->getPathname());
        $text = $file->text();
        $name = Str::random(40).'.'.$file->type;
        $path = CareerImport::disk()->putFileAs(CareerImport::folder((int) $this->currentUser->id()), $upload, $name);

        if ($path === false) {
            throw new RuntimeException('The CV could not be stored.');
        }

        try {
            return $this->start($text, [
                'file_path' => $path,
                'file_name' => Str::limit(CvReader::clean($upload->getClientOriginalName()), 200, '') ?: "cv.{$file->type}",
            ]);
        } catch (Throwable $exception) {
            CareerImport::disk()->delete($path);

            throw $exception;
        }
    }

    public function fromText(string $text): CareerImport
    {
        return $this->start(CvReader::clean($text));
    }

    /**
     * @param  array<string, string>  $file
     */
    private function start(string $text, array $file = []): CareerImport
    {
        return DB::transaction(function () use ($text, $file): CareerImport {
            $import = CareerImport::create($file);
            $version = ReadCv::PROMPT_VERSION;
            $task = $this->queue->add(ReadCv::NAME, [
                'import_id' => $import->id,
                'prompt_version' => $version,
                'instructions' => trim(File::get(resource_path('prompts/'.ReadCv::NAME."/v{$version}.md"))),
                'cv' => $text,
            ]);
            $import->update(['helper_task_id' => $task->id]);

            return $import;
        });
    }
}
