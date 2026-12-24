<?php

namespace App\Providers;

use App\HelperTasks\AiCheck;
use App\HelperTasks\ApplyOnLinkedIn;
use App\HelperTasks\AssessFit;
use App\HelperTasks\FillForm;
use App\HelperTasks\HelperTaskTypes;
use App\HelperTasks\LinkedInConnect;
use App\HelperTasks\LinkedInDisconnect;
use App\HelperTasks\ReadCv;
use App\HelperTasks\SearchLinkedInJobs;
use App\HelperTasks\TailorApplication;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(HelperTaskTypes::class, function (): HelperTaskTypes {
            $types = new HelperTaskTypes;
            $types->register(new AiCheck, new TailorApplication, new ReadCv, new AssessFit, new LinkedInConnect, new LinkedInDisconnect, new SearchLinkedInJobs, new ApplyOnLinkedIn, new FillForm);

            return $types;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
