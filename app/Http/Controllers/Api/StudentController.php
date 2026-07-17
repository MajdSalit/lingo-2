<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Interfaces\StudentServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    // PHP 8.1+ standard for Constructor Property Promotion
    // This defines the variable and injects it in one line of code!
    public function __construct(
        private readonly StudentServiceInterface $studentService
    ) {}

    /**
     * Display a listing of students.
     */
    public function index(): JsonResponse
    {
        $students = $this->studentService->getAllStudents();
        
        return response()->json([
            'status' => 'success',
            'data' => $students
        ], 200);
    }

    /**
     * Store a newly created student.
     */
    public function store(Request $request): JsonResponse
    {
        // Future CDC Logic: We will replace $request->all() with a validated DTO or FormRequest
        $student = $this->studentService->registerStudent($request->all());

        return response()->json([
            'status' => 'success',
            'message' => 'Student successfully registered.',
            'data' => $student
        ], 201);
    }
}