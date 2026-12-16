<?php

namespace Treconyl\ApexFinder;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Treconyl\ApexFinder\Console\DoctorCommand;

class ApexFinderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/apexfinder.php', 'apexfinder');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'apexfinder');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'apexfinder');

        foreach (['read', 'write'] as $kind) {
            RateLimiter::for('apexfinder-'.$kind, fn (Request $request) => Limit::perMinute((int) config('apexfinder.rate_limits.'.$kind, 300))
                ->by($kind.'|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }

        if ($this->app->runningInConsole()) {
            $this->commands([DoctorCommand::class]);
            $this->publishes([__DIR__.'/../config/apexfinder.php' => config_path('apexfinder.php')], 'apexfinder-config');
            $this->publishes([__DIR__.'/../dist' => public_path('vendor/apexfinder')], ['apexfinder-assets', 'laravel-assets']);
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/apexfinder')], 'apexfinder-views');
            $this->publishes([__DIR__.'/../lang' => $this->app->langPath('vendor/apexfinder')], 'apexfinder-lang');
        }
    }
}
