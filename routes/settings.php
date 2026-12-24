<?php

use App\Http\Controllers\Settings\AccountDeletionController;
use App\Http\Controllers\Settings\DataExportController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Middleware\ConfirmWhenPasswordless;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');

    // Also for someone who has not verified a new email: the data is theirs.
    Route::prefix('settings/data')->name('data-exports.')->controller(DataExportController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'store')->middleware('throttle:6,1,data-export')->name('store');
        Route::get('{export}', 'download')->whereNumber('export')->name('download');
    });
    // An account without a password signs in again to get here.
    Route::prefix('settings/data/account')->name('account-deletion.')->controller(AccountDeletionController::class)
        ->middleware(ConfirmWhenPasswordless::using(passwordTimeoutSeconds: 600))
        ->group(function () {
            Route::get('/', 'show')->name('show');
            Route::delete('/', 'destroy')->middleware('throttle:6,1,account-deletion')->name('destroy');
        });
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware([ConfirmWhenPasswordless::class, 'throttle:6,1'])
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
