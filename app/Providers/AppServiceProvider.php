<?php

namespace App\Providers;

use App\Interfaces\AuthServiceInterface;
use app\Interfaces\EmployeeServiceInterface;
use App\Interfaces\HomePageServiceInterface;
use App\Interfaces\StudentServiceInterface;
use App\Services\AuthService;
use App\Services\StudentService;
use Illuminate\Support\ServiceProvider;
use App\Services\EmployeeService;
use App\Services\HomePageService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // "Hey Laravel, whenever a Controller asks for the Interface, give them the real Service."
        $this->app->bind(StudentServiceInterface::class,StudentService::class);
        
        // Bind the Auth Interface to the concrete Service
        $this->app->bind(AuthServiceInterface::class, AuthService::class);

        $this->app->bind(EmployeeServiceInterface::class, EmployeeService::class);

        $this->app->bind(HomePageServiceInterface::class, HomePageService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
