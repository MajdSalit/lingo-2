<?php

namespace App\Providers;


use App\Decorators\CourseService\CachedCourseService;
use App\Decorators\CourseService\LoggedCourseService;
use App\Interfaces\AdminInterfaces\CourseServiceInterface;
use app\Interfaces\AdminInterfaces\EmployeeServiceInterface;
use App\Interfaces\AdminInterfaces\HomePageServiceInterface;
use App\Interfaces\AdminInterfaces\LanguageServiceInterface;
use App\Interfaces\AdminInterfaces\StudentServiceInterface;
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
use App\Services\StudentService;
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
        // When a Controller asks for CourseServiceInterface, assemble the AOP pipeline!
        $this->app->bind(CourseServiceInterface::class, function ($app) {
            
            // 1. Instantiate the absolute core (The Database logic)
            $baseService = $app->make(CourseService::class);
            
            // 2. Wrap it in the Caching Aspect
            $cachedService = new CachedCourseService($baseService);
            
            // 3. Wrap the Caching Aspect in the Logging Aspect
            // The Controller will receive THIS outer layer.
            return new LoggedCourseService($cachedService);
            
        });
        $this->app->bind(LanguageServiceInterface::class, LanguageService::class);
        // Secretary bindings by Komy Abo Fakher.
        $this->app->bind(ISecretaryGetAllStudents::class, SecretaryGetAllStudentsService::class);
        $this->app->bind(ISecretaryViewStudentCard::class, SecretaryViewStudentCardService::class);
        $this->app->bind(StudentServiceInterface::class, StudentService::class);
    }


    public function boot(): void
    {
        //
    }
}
/*       
        $this->app->bind(CourseServiceInterface::class, function ($app) {
            
            // 1. Instantiate the absolute core (The Database logic)
            $baseService = $app->make(CourseService::class);
            
            // 2. Wrap it in the Caching Aspect
            $cachedService = new CachedCourseService($baseService);
            
            // 3. Wrap the Caching Aspect in the Logging Aspect
            // The Controller will receive THIS outer layer.
            return new LoggedCourseService($cachedService);
            
        });
*/