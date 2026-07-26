<?php

namespace App\Providers;

use App\Interfaces\AdminInterfaces\CourseServiceInterface;
use app\Interfaces\AdminInterfaces\EmployeeServiceInterface;
use App\Interfaces\AdminInterfaces\HomePageServiceInterface;
use App\Interfaces\AdminInterfaces\LanguageServiceInterface;
use App\Interfaces\AuthServiceInterface;
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryGetAllStudents;
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryViewStudentCard;
use App\Services\AuthService;
use App\Services\CourseService;
use App\Services\EmployeeService;
use App\Services\HomePageService;
use App\Services\LanguageService;
use App\Services\SecretaryServices\Student_Management\SecretaryGetAllStudentsService;
use App\Services\SecretaryServices\Student_Management\SecretaryViewStudentCardService;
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

        $this->app->bind(CourseServiceInterface::class, CourseService::class);

        $this->app->bind(LanguageServiceInterface::class, LanguageService::class);
        // Secretary bindings by Komy Abo Fakher.
        $this->app->bind(ISecretaryGetAllStudents::class, SecretaryGetAllStudentsService::class);
        $this->app->bind(ISecretaryViewStudentCard::class, SecretaryViewStudentCardService::class);
    }


    public function boot(): void
    {
        //
    }
}
