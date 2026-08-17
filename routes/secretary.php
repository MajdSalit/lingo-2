<?php

use App\Http\Controllers\Api\SecretaryController;
use Illuminate\Support\Facades\Route;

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

