<?php

use App\Actions\DeleteAccount;
use App\Actions\ExportPersonalData;
use App\Actions\ImportJobFeed;
use App\Exceptions\UnreadableCv;
use App\HelperTasks\HelperTaskQueue;
use App\Models\JobFeed;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\CvReader;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Output\OutputInterface;

Artisan::command('helper-tasks:tidy', function (CurrentUser $currentUser, HelperTaskQueue $queue) {
    foreach (User::query()->lazyById() as $user) {
        $currentUser->run($user, function () use ($queue): void {
            $queue->releaseExpired();
            $queue->cancelNotAllowed();
            $queue->deleteOldData();
        });
    }
})->purpose('Take back tasks of helpers that disappeared, cancel those switched off and delete old task data');

// Only for CvFile, which runs it apart because the file is untrusted. The answer
// goes to the standard output as JSON.
Artisan::command('career-import:read {path} {type}', function (CvReader $reader, string $path, string $type) {
    try {
        $answer = ['text' => $reader->read($path, $type === 'pdf' ? 'pdf' : 'docx')];
    } catch (UnreadableCv $exception) {
        $answer = ['reason' => $exception->reason];
    }

    $this->output->write(json_encode($answer, JSON_THROW_ON_ERROR), false, OutputInterface::OUTPUT_RAW);
})->purpose('Take the text out of an uploaded CV')->setHidden();

Artisan::command('jobs:import', function (ImportJobFeed $import) {
    $ran = false;

    foreach (JobFeed::waiting() as $feed) {
        if ($ran) {
            // Many companies share one service.
            Sleep::for(1)->second();
        }

        $ran = $import->handle($feed);
    }
})->purpose('Bring the shared jobs up to date, when it is time to');

Artisan::command('personal-data:export', function (ExportPersonalData $export) {
    $export->work();
})->purpose('Prepare the exports people asked for and delete the old ones');

Artisan::command('accounts:finish-deleting', function (DeleteAccount $delete) {
    $delete->finishAll();
})->purpose('Finish deleting the accounts where something failed');

Schedule::command('personal-data:export')->everyMinute()->withoutOverlapping(60);
Schedule::command('accounts:finish-deleting')->everyTenMinutes()->withoutOverlapping(60);
// The email of who asked is in them.
Schedule::command('auth:clear-resets')->hourly();
// Laravel leaves what expired, such as counts of attempts to sign in.
Schedule::call(fn () => DB::table((string) config('cache.stores.database.table'))->where('expiration', '<', now()->timestamp)->delete())
    ->name('delete-expired-cache')->hourly()->when(fn () => config('cache.default') === 'database');
Schedule::command('helper-tasks:tidy')->everyMinute()->withoutOverlapping(10);
Schedule::command('jobs:import')->everyMinute()->withoutOverlapping(JobFeed::MAX_MINUTES);
