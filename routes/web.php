<?php

use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\ApplicationBatchController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\ApplicationEmailController;
use App\Http\Controllers\ApplicationFileController;
use App\Http\Controllers\ApplicationKitController;
use App\Http\Controllers\ApplicationResultController;
use App\Http\Controllers\ApplicationStatusController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\CareerFactController;
use App\Http\Controllers\CareerImportController;
use App\Http\Controllers\CareerProfileController;
use App\Http\Controllers\CareerProposalController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FitAssessmentController;
use App\Http\Controllers\FormFillController;
use App\Http\Controllers\GmailController;
use App\Http\Controllers\HelperController;
use App\Http\Controllers\HelperTaskController;
use App\Http\Controllers\JobPostingController;
use App\Http\Controllers\LinkedInController;
use App\Http\Controllers\LinkedInSearchController;
use App\Http\Controllers\LinkedInSubmissionController;
use App\Http\Controllers\ReminderController;
use App\Http\Controllers\SavedAnswerController;
use App\Http\Controllers\SavedJobSearchController;
use App\Http\Middleware\EnsureAdministrator;
use App\Http\Middleware\EnsureLinkedInIsOn;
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
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::name('reminders.')->controller(ReminderController::class)->group(function () {
        Route::post('applications/{application}/reminders', 'store')->whereNumber('application')->name('store');
        Route::post('applications/{application}/reminders/automatic', 'automatic')->whereNumber('application')->name('automatic');
        Route::patch('reminders/days', 'days')->name('days');
        Route::patch('reminders/{reminder}', 'update')->whereNumber('reminder')->name('update');
    });
    Route::prefix('jobs')->name('jobs.')->controller(JobPostingController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('read-link', 'readLink')->middleware('throttle:20,1')->name('read-link');
        Route::post('fit', [FitAssessmentController::class, 'store'])->middleware('throttle:20,1,job-fit')->name('fit');
        Route::get('{job}', 'show')->whereNumber('job')->name('show');
        Route::patch('{job}/archive', 'archive')->whereNumber('job')->name('archive');
        Route::patch('{job}/restore', 'restore')->whereNumber('job')->name('restore');
        Route::post('{job}/separation', 'separate')->whereNumber('job')->name('separate');
        Route::delete('{job}/separation', 'unite')->whereNumber('job')->name('unite');
    });
    Route::prefix('jobs/searches')->name('job-searches.')->controller(SavedJobSearchController::class)->group(function () {
        Route::post('/', 'store')->name('store');
        Route::post('{search}/open', 'open')->whereNumber('search')->name('open');
        Route::delete('{search}', 'destroy')->whereNumber('search')->name('destroy');
    });
    Route::prefix('jobs/companies')->name('companies.')->controller(CompanyController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('look', 'look')->middleware('throttle:20,1,company-page')->name('look');
        Route::post('/', 'store')->middleware('throttle:20,1,company-page')->name('store');
        Route::delete('{company}', 'destroy')->whereNumber('company')->name('destroy');
    });
    Route::middleware(EnsureLinkedInIsOn::class)->prefix('jobs/linkedin')->name('linkedin-searches.')->controller(LinkedInSearchController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('{search}/run', 'run')->whereNumber('search')->name('run');
        Route::delete('{search}', 'destroy')->whereNumber('search')->name('destroy');
    });
    Route::name('applications.')->controller(ApplicationController::class)->group(function () {
        Route::get('applications', 'index')->name('index');
        Route::get('applications/results', ApplicationResultController::class)->name('results');
        Route::get('applications/{application}', 'show')->whereNumber('application')->name('show');
        Route::post('applications/{application}/drafts', 'again')->whereNumber('application')->name('again');
        Route::post('applications/{application}/edits', 'edit')->whereNumber('application')->name('edit');
        Route::post('applications/{application}/restore', 'restore')->whereNumber('application')->name('restore');
        Route::post('applications/{application}/approval', 'approve')->whereNumber('application')->name('approve');
        Route::delete('applications/{application}/approval', 'reopen')->whereNumber('application')->name('reopen');
        Route::post('jobs/{job}/application', 'store')->whereNumber('job')->name('store');
    });
    Route::prefix('applications/batches')->name('batches.')->controller(ApplicationBatchController::class)->group(function () {
        Route::post('/', 'store')->middleware('throttle:20,1,application-batch')->name('store');
        Route::get('{batch}', 'show')->whereNumber('batch')->name('show');
        Route::post('{batch}/review', 'review')->whereNumber('batch')->name('review');
        Route::post('{batch}/later', 'later')->whereNumber('batch')->name('later');
        Route::post('{batch}/discard', 'discard')->whereNumber('batch')->name('discard');
        Route::post('{batch}/cancel', 'cancel')->whereNumber('batch')->name('cancel');
        Route::post('{batch}/ai', 'changeAi')->whereNumber('batch')->name('ai');
        Route::post('{batch}/items/{item}/retry', 'retry')->whereNumber(['batch', 'item'])->name('retry');
    });
    Route::prefix('applications/{application}')->whereNumber('application')->name('applications.')->controller(ApplicationStatusController::class)->group(function () {
        Route::post('status', 'store')->name('status');
        Route::post('correction', 'correct')->name('correct');
        Route::post('notes', 'note')->name('note');
        Route::post('form/outcome', 'formOutcome')->name('form-outcome');
    });
    Route::middleware(EnsureLinkedInIsOn::class)->prefix('applications/{application}/linkedin')->whereNumber('application')->name('linkedin-submissions.')->controller(LinkedInSubmissionController::class)->group(function () {
        Route::post('/', 'store')->name('store');
        Route::post('answers', 'answer')->name('answer');
        Route::post('confirmation', 'confirm')->name('confirm');
        Route::delete('/', 'destroy')->name('destroy');
    });
    Route::prefix('applications/{application}/form')->whereNumber('application')->name('form-fills.')->controller(FormFillController::class)->group(function () {
        Route::post('/', 'store')->middleware('throttle:20,1,form-fill')->name('store');
        Route::delete('/', 'destroy')->name('destroy');
    });
    Route::prefix('applications/{application}/email')->whereNumber('application')->name('applications.')->controller(ApplicationEmailController::class)->group(function () {
        Route::get('/', 'show')->name('email');
        Route::post('/', 'send')->middleware('throttle:20,1,application-email')->name('send');
        Route::post('outcome', 'settle')->name('settle');
    });
    Route::prefix('applications/{application}/kit')->whereNumber('application')->name('applications.')->controller(ApplicationKitController::class)->group(function () {
        Route::get('/', 'show')->name('kit');
        Route::put('link', 'updateLink')->name('kit-link');
    });
    Route::get('applications/{application}/versions/{version}/{document}', [ApplicationFileController::class, 'show'])
        ->whereNumber(['application', 'version'])->middleware('throttle:60,1,application-files')->name('applications.file');
    Route::get('career-profile', [CareerProfileController::class, 'show'])->name('career-profile.show');
    Route::prefix('career-profile/facts')->name('career-facts.')->controller(CareerFactController::class)->group(function () {
        Route::post('/', 'store')->name('store');
        Route::put('{fact}', 'update')->name('update');
        Route::patch('{fact}/confirm', 'confirm')->name('confirm');
        Route::patch('{fact}/move', 'move')->name('move');
        Route::delete('{fact}', 'destroy')->name('destroy');
    });
    Route::prefix('career-profile')->name('career-imports.')->controller(CareerImportController::class)->group(function () {
        Route::get('import', 'show')->name('show');
        Route::post('import', 'store')->middleware('throttle:20,1,career-import')->name('store');
        Route::get('imports/{import}/file', 'file')->whereNumber('import')->name('file');
        Route::delete('imports/{import}/file', 'destroyFile')->whereNumber('import')->name('destroy-file');
        Route::post('imports/{import}/retry', 'retry')->whereNumber('import')->name('retry');
        Route::post('imports/{import}/accept', 'acceptSection')->whereNumber('import')->name('accept-section');
        Route::delete('imports/{import}', 'destroy')->whereNumber('import')->name('destroy');
    });
    Route::prefix('career-profile/proposals')->name('career-proposals.')->controller(CareerProposalController::class)->group(function () {
        Route::put('{proposal}', 'update')->name('update');
        Route::post('{proposal}/accept', 'accept')->name('accept');
        Route::delete('{proposal}', 'destroy')->name('destroy');
    });
    Route::inertia('settings', 'settings/Index')->name('settings.index');
    Route::prefix('settings/gmail')->name('gmail.')->controller(GmailController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::delete('/', 'destroy')->name('destroy');
        Route::get('connect', 'connect')->middleware('throttle:20,1,gmail')->name('connect');
        Route::get('callback', 'callback')->middleware('throttle:20,1,gmail')->name('callback');
    });
    Route::prefix('settings/helper')->name('helpers.')->controller(HelperController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('code', 'storeCode')->middleware('throttle:20,1,helper-code')->name('code');
        Route::post('check', 'check')->name('check');
        Route::put('ai', 'updateAi')->name('ai');
        Route::post('ai/resume', 'resumeAi')->name('ai.resume');
        Route::delete('{helper}', 'destroy')->whereNumber('helper')->name('destroy');
    });
    Route::prefix('settings/helper/tasks')->name('helper-tasks.')->controller(HelperTaskController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('{task}/retry', 'retry')->name('retry');
        Route::post('{task}/cancel', 'cancel')->name('cancel');
        Route::post('{task}/ai', 'changeAi')->name('ai');
    });
    Route::middleware(EnsureLinkedInIsOn::class)->prefix('settings/linkedin')->name('linkedin.')->controller(LinkedInController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('connect', 'connect')->name('connect');
        Route::post('disconnect', 'disconnect')->name('disconnect');
        Route::post('resume', 'resume')->name('resume');
        Route::put('limits', 'updateLimits')->name('limits');
        Route::put('review', 'updateReview')->name('review');
    });
    Route::prefix('settings/answers')->name('saved-answers.')->controller(SavedAnswerController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('{answer}', 'update')->whereNumber('answer')->name('update');
        Route::delete('{answer}', 'destroy')->whereNumber('answer')->name('destroy');
    });
});

// Without `auth`, so a guest also gets 404 and not the login.
Route::middleware(EnsureAdministrator::class)->prefix('admin/settings')->name('admin.settings.')->controller(AdminSettingsController::class)->group(function () {
    Route::get('/', 'edit')->name('edit');
    Route::put('linkedin', 'updateLinkedIn')->name('linkedin');
    Route::put('itjobs', 'updateItJobs')->name('itjobs');
    Route::post('itjobs/run', 'runItJobs')->name('itjobs.run');
});

require __DIR__.'/settings.php';
