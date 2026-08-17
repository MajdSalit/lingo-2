<?php

use App\Http\Controllers\Api\Admin\CourseController;
use App\Http\Controllers\Api\Admin\EmployeeController;
use App\Http\Controllers\Api\Admin\FinanceController;
use App\Http\Controllers\Api\Admin\HomePageController;
use App\Http\Controllers\Api\Admin\InstituteController;
use App\Http\Controllers\Api\Admin\LanguageController;
use App\Http\Controllers\Api\Admin\LibraryController;
use App\Http\Controllers\Api\Admin\ProfileController;
use App\Http\Controllers\Api\Admin\RemovedUserController;
use App\Http\Controllers\Api\Admin\StudentController;
use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin routes
|--------------------------------------------------------------------------
| Split out of routes/api.php on 2026-08-17 (spec §4.3). NO PREFIX — every
| URL here is flat and unchanged, because the Postman contract writes them
| flat. Registered under the `api` middleware and the /api prefix by
| RouteServiceProvider, exactly as api.php is.
*/

Route::middleware('auth:sanctum')->group(function () {

    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('/createEmployee', [EmployeeController::class, 'createEmployee']);
    Route::get('/dashboard/admin', [HomePageController::class, 'adminDashboard']);
    Route::get('/getAllLanguages', [LanguageController::class, 'getAllLanguages']);

    // 1. Add Language
    Route::post('/addLanguage', [LanguageController::class, 'store']);

    // 2. Delete Language
    Route::delete('/languages/{id}', [LanguageController::class, 'destroy']);

    // 3. Get Courses for a specific Language
    Route::get('/languages/{id}/courses', [LanguageController::class, 'courses']);

    Route::get('/courses/{id}/details', [CourseController::class, 'getCourseDetails']);
    // getting all the students
    Route::get('/getAllStudent', [StudentController::class, 'getAllStudent']);

    Route::get('/getStudentDetails/{id}', [StudentController::class, 'getStudentDetails']);

    Route::post('/blacklistStudent/{id}', [StudentController::class, 'blacklist']);

    // Add this with your other student-specific POST routes
    Route::post('/students/{id}/notes', [StudentController::class, 'storeNote']);

    Route::get('/getAllStaff', [EmployeeController::class, 'getAllStaff']);

    /**
     * ----------------------------------------------------------
     *  Admin > Library
     * ----------------------------------------------------------
     */
    Route::get('/getAllLanguagesFiles', [LibraryController::class, 'getAllLanguagesFiles']);
    Route::get('/getAllPlacementTestFiles', [LibraryController::class, 'getAllPlacementTestFiles']);
    Route::post('/addTestFile', [LibraryController::class, 'addTestFile']);
    Route::post('/editTestFile/{id}', [LibraryController::class, 'editTestFile']);
    Route::delete('/deleteTestFile/{id}', [LibraryController::class, 'deleteTestFile']);

    /**
     * ----------------------------------------------------------
     *  Admin > Settings
     * ----------------------------------------------------------
     */
    Route::get('/getPersonalInformation', [ProfileController::class, 'getPersonalInformation']);
    Route::post('/updatePersonalInformation', [ProfileController::class, 'updatePersonalInformation']);
    Route::post('/updateAvatar', [ProfileController::class, 'updateAvatar']);

    Route::get('/getInstituteInformation', [InstituteController::class, 'getInstituteInformation']);
    Route::put('/updateInstituteInformation', [InstituteController::class, 'updateInstituteInformation']);

    Route::get('/getInstituteWorkingHours', [InstituteController::class, 'getInstituteWorkingHours']);
    Route::put('/editInstituteWorkingHours', [InstituteController::class, 'editInstituteWorkingHours']);

    Route::get('/getAllRemovedUsers', [RemovedUserController::class, 'getAllRemovedUsers']);
    Route::post('/activateRemovedUser/{id}', [RemovedUserController::class, 'activateRemovedUser']);

    Route::get('/getAllInvoices', [FinanceController::class, 'getAllInvoices']);
    Route::get('/getSalaries', [FinanceController::class, 'getSalaries']);
    Route::patch('/editSalary/{employeeId}', [FinanceController::class, 'editSalary']);
});
