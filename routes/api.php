<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\SecretaryController;
use App\Http\Controllers\Api\StudentController;
use Illuminate\Support\Facades\Route;


// Public Route (No auth required to hit this)
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    
    Route::post('logout' , [AuthController::class ,'logout']);
    Route::post('/createEmployee', [EmployeeController::class, 'createEmployee']);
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