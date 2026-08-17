<?php

use App\Http\Controllers\Api\Student\CatalogController;
use App\Http\Controllers\Api\Student\CourseController as StudentCourseController;
use App\Http\Controllers\Api\Student\ExamController;
use App\Http\Controllers\Api\Student\HomeController;
use App\Http\Controllers\Api\Student\NotificationController;
use App\Http\Controllers\Api\Student\ProfileController as StudentProfileController;
use App\Http\Controllers\Api\Student\SessionController;
use App\Http\Controllers\Api\Student\ToolsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Student routes
|--------------------------------------------------------------------------
| Split out of routes/api.php on 2026-08-17 (spec §4.3). The `v1` prefix
| below is the one the URLs already carried — the split adds no prefix of
| its own. Registered under the `api` middleware and the /api prefix by
| RouteServiceProvider, exactly as api.php is.
*/

Route::middleware('auth:sanctum')->group(function () {

    /**
     * ----------------------------------------------------------
     *  Student role — 21 endpoints from the frontend CDC
     * ----------------------------------------------------------
     * Paths are cleaned from the CDC (which carries literal spaces in
     * "Book _appointment", "renew_ course" and the "course_ id" query key)
     * and all response/request keys are snake_case.
     */
    Route::prefix('v1')->group(function () {
        //home page
        Route::get('/getHomePage', [HomeController::class, 'getHomePage']);


        // Catalog
        Route::get('/courses', [CatalogController::class, 'featuredCourses']);
        Route::get('/faculty', [CatalogController::class, 'faculty']);
        Route::get('/languages', [CatalogController::class, 'languages']);
        Route::get('/working-hours', [CatalogController::class, 'workingHours']);

        // Courses
        Route::get('/courses/my-courses', [StudentCourseController::class, 'myCourses']);
        Route::get('/courses-completed', [StudentCourseController::class, 'completed']);
        Route::get('/my-course-details', [StudentCourseController::class, 'details']);
        Route::post('/book-appointment', [StudentCourseController::class, 'bookAppointment']);
        Route::post('/renew-course', [StudentCourseController::class, 'renew']);

        // Exams
        Route::get('/exams/questions', [ExamController::class, 'questions']);
        Route::post('/exams/submit', [ExamController::class, 'submit']);
        Route::post('/international-exam-request', [ExamController::class, 'internationalRequest']);

        // Sessions
        Route::get('/booked-sessions', [SessionController::class, 'booked']);
        Route::get('/session-instructors', [SessionController::class, 'instructors']);
        Route::get('/instructor-schedule', [SessionController::class, 'instructorSchedule']);
        Route::post('/book-session', [SessionController::class, 'book']);

        // Profile
        Route::get('/profile', [StudentProfileController::class, 'show']);
        // PUT is what the contract documents, but PHP does not populate $_FILES on PUT,
        // so the avatar upload only works over POST. Both verbs hit the same handler.
        Route::match(['put', 'post'], '/update-profile', [StudentProfileController::class, 'update']);

        // Tools
        Route::get('/tools', [ToolsController::class, 'index']);

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/fcm-token', [NotificationController::class, 'storeFcmToken']);
    });
});
