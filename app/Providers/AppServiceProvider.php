<?php

namespace App\Providers;

use App\Interfaces\AuthServiceInterface;
use app\Interfaces\EmployeeServiceInterface;
use App\Interfaces\HomePageServiceInterface;
use App\Interfaces\LanguageServiceInterface;
use App\Services\AuthService;
use App\Services\EmployeeService;
use App\Services\HomePageService;
use App\Services\LanguageService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {        
        // Bind the Auth Interface to the concrete Service
        $this->app->bind(AuthServiceInterface::class, AuthService::class);

        $this->app->bind(EmployeeServiceInterface::class, EmployeeService::class);

        $this->app->bind(HomePageServiceInterface::class, HomePageService::class);

        $this->app->bind(LanguageServiceInterface::class, LanguageService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
