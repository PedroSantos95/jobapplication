<?php

use App\HelperTasks\HelperTaskQueue;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('helper-tasks:tidy', function (CurrentUser $currentUser, HelperTaskQueue $queue) {
    foreach (User::query()->lazyById() as $user) {
        $currentUser->run($user, function () use ($queue): void {
            $queue->releaseExpired();
            $queue->cancelNotAllowed();
            $queue->deleteOldData();
        });
    }
})->purpose('Take back tasks of helpers that disappeared, cancel those switched off and delete old task data');

Schedule::command('helper-tasks:tidy')->everyMinute()->withoutOverlapping(10);
