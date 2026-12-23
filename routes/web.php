<?php

use App\Http\Controllers\Auth\GoogleController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', fn () => Auth::check() ? to_route('dashboard') : Inertia::render('Welcome', [
    'canUseGoogle' => GoogleController::isConfigured(),
]))->name('home');

// Not limited to guests: a signed-in person also confirms who they are here.
Route::middleware('throttle:20,1')->group(function () {
    Route::get('auth/google/redirect', [GoogleController::class, 'redirect'])->name('google.redirect');
    Route::get('auth/google/callback', [GoogleController::class, 'callback'])->name('google.callback');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // Início, the home screen.
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
    Route::inertia('jobs', 'jobs/Index')->name('jobs.index');
    Route::inertia('applications', 'applications/Index')->name('applications.index');
    Route::inertia('career-profile', 'career-profile/Show')->name('career-profile.show');
    Route::inertia('settings', 'settings/Index')->name('settings.index');
});

require __DIR__.'/settings.php';
