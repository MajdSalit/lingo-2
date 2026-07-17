<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // "Hey Laravel, whenever a Controller asks for the Interface, give them the real Service."
        $this->app->bind(
            \App\Interfaces\StudentServiceInterface::class,
            \App\Services\StudentService::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
