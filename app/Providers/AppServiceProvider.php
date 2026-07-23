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
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryGetAllStudents;
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryViewStudentCard;
use App\Interfaces\StudentServiceInterface;
use App\Services\AuthService;
use App\Services\EmployeeService;
use App\Services\SecretaryServices\Student_Management\SecretaryGetAllStudentsService;
use App\Services\SecretaryServices\Student_Management\SecretaryViewStudentCardService;
use App\Services\StudentService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {        
    {
        // "Hey Laravel, whenever a Controller asks for the Interface, give them the real Service."
        $this->app->bind(StudentServiceInterface::class, StudentService::class);

        // Bind the Auth Interface to the concrete Service
        $this->app->bind(AuthServiceInterface::class, AuthService::class);

        $this->app->bind(EmployeeServiceInterface::class, EmployeeService::class);

        $this->app->bind(HomePageServiceInterface::class, HomePageService::class);

        $this->app->bind(LanguageServiceInterface::class, LanguageService::class);
        // Secretary bindings by Komy Abo Fakher.
        $this->app->bind(ISecretaryGetAllStudents::class, SecretaryGetAllStudentsService::class);
        $this->app->bind(ISecretaryViewStudentCard::class, SecretaryViewStudentCardService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
