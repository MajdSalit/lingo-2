<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\StudentController;
use Illuminate\Support\Facades\Route;


// Public Route (No auth required to hit this)
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    
    Route::post('logout' , [AuthController::class ,'logout']);
    Route::post('/createEmployee', [EmployeeController::class, 'createEmployee']);
});
