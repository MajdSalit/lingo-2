<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\StudentController;
use Illuminate\Support\Facades\Route;


// Public Route (No auth required to hit this)
Route::post('/login', [AuthController::class, 'login']);

// Grouping by middleware (assuming they need to be logged in and have a branch)
Route::middleware('auth:sanctum')->group(function () {
    
    // This single line creates all standard API routes (index, store, show, update, destroy)
    Route::apiResource('students', StudentController::class);
    
});
