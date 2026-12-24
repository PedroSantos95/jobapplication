<?php

namespace App\Actions;

use App\Models\Application;
use App\Models\ApplicationBatchItem;
use App\Models\ApplicationFile;
use App\Models\CareerImport;
use App\Models\DataExport;
use App\Models\FitAssessment;
use App\Models\FollowedCompany;
use App\Models\JobArchive;
use App\Models\JobPosting;
use App\Models\JobSeparation;
use App\Models\User;
use App\Models\UserOwnedModel;
use App\Support\CurrentUser;
use App\Support\PersonalData;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Gives a person a copy of everything in PersonalData: a ZIP with one JSON
 * file and their documents. The schedule prepares it, and deletes it after
 * `keep_days`.
 */
class ExportPersonalData
{
    /** For longer than any export takes. After this it must have been killed. */
    private const int MAX_SECONDS = 1800;

    private const string DOCUMENTS = 'documentos';

    public function __construct(private CurrentUser $currentUser) {}

    /**
     * Whoever holds it is the only one to write or delete the files of this
     * person's exports.
     */
    public static function lock(int $userId): Lock
    {
        return Cache::lock("personal-data-{$userId}", self::MAX_SECONDS);
    }

    /**
     * Ask for one, in place of the last. One still being prepared stays.
     */
    public function request(): DataExport
    {
        $current = DataExport::query()->first();

        if ($current?->state() === 'preparing') {
            return $current;
        }

        $current?->delete();

        return DataExport::query()->createOrFirst([]);
    }

    /** Prepare the exports that wait, and delete those whose time is over. */
    public function work(): void
    {
        $people = User::query()
            ->whereNull('deletion_requested_at')
            ->whereIn('id', DB::table('data_exports')->select('user_id'))
            ->get();

        foreach ($people as $user) {
            try {
                self::lock($user->id)->get(fn () => $this->currentUser->run($user, fn () => $this->workFor($user)));
            } catch (Throwable $exception) {
                // Those of other people go on.
                report($exception);
            }
        }
    }

    private function workFor(User $user): void
    {
        $export = DataExport::query()->first();

        if ($export?->state() === 'expired') {
            $export->delete();
        }

        if ($export?->state() !== 'preparing') {
            return;
        }

        $export->forceFill(['attempts' => $export->attempts + 1])->save();

        try {
            $this->prepare($export, $user);
        } catch (Throwable $exception) {
            if ($export->attempts >= config()->integer('data_export.max_attempts')) {
                DataExport::query()->whereKey($export->id)->update(['failed_at' => now()]);
            }

            throw $exception;
        }
    }

    private function prepare(DataExport $export, User $user): void
    {
        $disk = DataExport::disk();
        $folder = DataExport::folder($user->id);
        // What an attempt that was cut short may have left.
        $disk->deleteDirectory($folder);

        // In one transaction, so the parts fit together.
        [$data, $documents] = DB::transaction(fn () => $this->read($user));

        $path = $folder.'/'.Str::random(40).'.zip';
        $disk->makeDirectory($folder);
        $this->write($disk->path($path), [
            'LEIA-ME.txt' => __('data_export.readme', ['app' => config('app.name')]),
            'dados.json' => json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ...$documents,
        ]);

        $kept = DataExport::query()->whereKey($export->id)->update([
            'file_path' => $path,
            'size' => $disk->size($path),
            'ready_at' => now(),
            'expires_at' => now()->addDays(config()->integer('data_export.keep_days')),
        ]);

        // The account was deleted meanwhile.
        if ($kept === 0) {
            $disk->deleteDirectory($folder);
        }
    }

    /**
     * @param  array<string, string>  $files
     */
    private function write(string $path, array $files): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('The export could not be created.');
        }

        $written = true;

        foreach ($files as $name => $contents) {
            $written = $zip->addFromString($name, $contents) && $written;
        }

        if (! $zip->close() || ! $written) {
            throw new RuntimeException('The export could not be written.');
        }
    }

    /**
     * @return array{array<string, mixed>, array<string, string>} The data, and the documents by name
     */
    private function read(User $user): array
    {
        $documents = [];
        $data = [
            'exported_at' => now()->toJSON(),
            'users' => [
                ...$user->setHidden(PersonalData::ACCOUNT_LEFT_OUT)->attributesToArray(),
                'has_password' => $user->hasPassword(),
                'signs_in_with_google' => $user->google_id !== null,
            ],
        ];

        foreach (PersonalData::RECORDS as $model => [, $leftOut]) {
            $rows = [];

            foreach ($model::query()->where('user_id', $user->id)->orderBy((new $model)->getKeyName())->get() as $record) {
                $document = $this->document($record);

                if ($document !== null) {
                    [$name, $contents] = $document;
                    $documents[$name] = $contents;
                }

                $rows[] = [
                    ...$record->setHidden(['user_id', ...$leftOut])->attributesToArray(),
                    ...($document === null ? [] : ['document' => $document[0]]),
                    ...$this->company($record),
                ];
            }

            $data[(new $model)->getTable()] = $rows;
        }

        foreach (PersonalData::TABLES as $table => [$person, $leftOut]) {
            $data[$table] = DB::table($table)->where($person, $user->id)->get()
                ->map(fn (object $row) => array_diff_key((array) $row, array_flip([$person, ...$leftOut])))
                ->all();
        }

        // Not theirs, but their records say nothing without them.
        $data['shared_jobs'] = $this->sharedJobs();

        return [$data, $documents];
    }

    /**
     * What a followed company is called and where: its own record has only an ID.
     *
     * @return array<string, mixed>
     */
    private function company(UserOwnedModel $record): array
    {
        return $record instanceof FollowedCompany
            ? ['company' => [...$record->feed->only(['name', 'source']), 'address' => $record->feed->address()]]
            : [];
    }

    /**
     * @return array{string, string}|null The name in the export, and the bytes
     */
    private function document(UserOwnedModel $record): ?array
    {
        if ($record instanceof ApplicationFile) {
            return [sprintf('%s/candidatura-%d-%s', self::DOCUMENTS, $record->id, self::fileName($record->name)), $record->contents()];
        }

        if ($record instanceof CareerImport && $record->file_path !== null) {
            $contents = CareerImport::disk()->get($record->file_path) ?? throw new RuntimeException('An uploaded CV could not be read.');

            return [sprintf('%s/cv-carregado-%s', self::DOCUMENTS, self::fileName((string) $record->file_name)), $contents];
        }

        return null;
    }

    /** Safe on every system. The person may have chosen the name. */
    private static function fileName(string $name): string
    {
        return (string) preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/u', '-', $name);
    }

    /**
     * The shared jobs that the person did something about.
     *
     * @return list<array<string, mixed>>
     */
    private function sharedJobs(): array
    {
        $query = JobPosting::shared()->where(function ($query): void {
            foreach ([JobArchive::class, JobSeparation::class, FitAssessment::class, Application::class, ApplicationBatchItem::class] as $model) {
                $query->orWhereIn('id', $model::query()->whereNotNull('job_posting_id')->select('job_posting_id'));
            }
        });

        return array_values($query->orderBy('id')->get()
            ->map(fn (JobPosting $job) => $job->setHidden(['user_id', ...PersonalData::RECORDS[JobPosting::class][1]])->attributesToArray())
            ->all());
    }
}
