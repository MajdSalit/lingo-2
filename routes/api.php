<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\StudentController;

// Grouping by middleware (assuming they need to be logged in and have a branch)
Route::middleware('auth:sanctum')->group(function () {
    
    // This single line creates all standard API routes (index, store, show, update, destroy)
    Route::apiResource('students', StudentController::class);
    
});
