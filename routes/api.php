<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\HomePageController;
use App\Http\Controllers\Api\LanguageController;
use App\Http\Controllers\Api\SecretaryController;
use App\Http\Controllers\Api\StudentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

// Public Route (No auth required to hit this)
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    
    Route::post('logout' , [AuthController::class ,'logout']);
    Route::post('/createEmployee', [EmployeeController::class, 'createEmployee']);
    Route::get('/dashboard/admin', [HomePageController::class, 'adminDashboard']);
    Route::get('/getAllLanguages', [LanguageController::class, 'getAllLanguages']);
    
    // 1. Add Language
    Route::post('/languages', [LanguageController::class, 'store']);

    // 2. Delete Language
    Route::delete('/languages/{id}', [LanguageController::class, 'destroy']);

    // 3. Get Courses for a specific Language
    Route::get('/languages/{id}/courses', [LanguageController::class, 'courses']);

    Route::get('/courses/{id}/details', [CourseController::class, 'getCourseDetails']);
    //getting all the students
    Route::get('/getAllStudent', [StudentController::class, 'getAllStudent']);

    Route::get('/getStudentDetails/{id}', [StudentController::class, 'getStudentDetails']);

    Route::post('/blacklistStudent/{id}', [StudentController::class, 'blacklist']);

    // Add this with your other student-specific POST routes
    Route::post('/students/{id}/notes', [StudentController::class, 'storeNote']);

    Route::get('/getAllStaff', [EmployeeController::class, 'getAllStaff']);
});


/*used for testing the data laravel recieves from jmeter requests
//guide on using this API:
1-first of all you point the jmeter request on this API 
2-launch the request
3-open the following path Lingo/storage/logs/laravel.log
4-check the values that appear at the end of the log*/
Route::post('/test-jmeter', function (Request $request) {
    Log::info('--- JMeter Request Received ---');
    Log::info('Headers:', $request->headers->all());
    Log::info('Raw Body:', [$request->getContent()]);
    Log::info('Parsed Data:', $request->all());
    
    return response()->json(['status' => 'received']);
});


/**
 * ----------------------------------------------------------
 *  Secretary API's by Komei.A.Fakeher 7/22/2026
 * ----------------------------------------------------------
 */

Route::get('/Dashboard',[SecretaryController::class, 'getDashboard']);//->middleware('auth:sanctum');
// student management
Route::get('/getAllStudents',[SecretaryController::class, 'getAllStudents']);//->middleware('auth:sanctum');
Route::post('/viewStudentCard',[SecretaryController::class, 'viewStudentCard']);//->middleware('auth:sanctum');
// sessions management