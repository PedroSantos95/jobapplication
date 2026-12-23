<?php

use App\Http\Controllers\Helper\LinkedInController;
use App\Http\Controllers\Helper\TaskController;
use App\Http\Middleware\EnsureLinkedInIsOn;
use Illuminate\Support\Facades\Route;

// The API of the desktop helper. `contracts/README.md` describes it.
Route::controller(TaskController::class)->prefix('tasks')->name('tasks.')->group(function () {
    Route::post('next', 'next')->name('next');
    Route::post('{task}/renew', 'renew')->name('renew');
    Route::post('{task}/submission', 'startSubmission')->name('submission');
    Route::post('{task}/part', 'keepPart')->name('part');
    Route::post('{task}/result', 'complete')->name('result');
    Route::post('{task}/stop', 'stop')->name('stop');
});

Route::post('linkedin/report', [LinkedInController::class, 'report'])
    ->middleware(EnsureLinkedInIsOn::class)
    ->name('linkedin.report');
