<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\StudentResource;
use App\Interfaces\AdminInterfaces\StudentServiceInterface;
use Illuminate\Http\JsonResponse;

class StudentController extends Controller
{
    public function __construct(private StudentServiceInterface $studentService) {}

    public function index(): JsonResponse
    {
        // Fetch 8 students per page (as per the CDC)
        $paginatedStudents = $this->studentService->getAllStudentsPaginated(8);

        // Laravel's ResourceCollection will automatically generate the 'data', 'meta', and 'links' format!
        $resourceCollection = StudentResource::collection($paginatedStudents)->response()->getData(true);

        return response()->json([
            'status'  => true,
            'message' => 'Students retrieved successfully',
            'data'    => $resourceCollection['data'],
            'meta'    => [
                'current_page' => $resourceCollection['meta']['current_page'],
                'last_page'    => $resourceCollection['meta']['last_page'],
                'per_page'     => $resourceCollection['meta']['per_page'],
                'total'        => $resourceCollection['meta']['total'],
            ]
        ], 200);
    }
}