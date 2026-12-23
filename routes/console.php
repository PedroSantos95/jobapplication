<?php

use App\Exceptions\UnreadableCv;
use App\HelperTasks\HelperTaskQueue;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\CvReader;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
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

Schedule::command('helper-tasks:tidy')->everyMinute()->withoutOverlapping(10);
