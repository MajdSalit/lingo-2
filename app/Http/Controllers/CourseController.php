<?php

namespace App\Http\Controllers;

use App\Services\CourseService;
use App\Http\Resources\CourseDetailsResource;
use Illuminate\Http\JsonResponse;

class CourseController extends Controller
{
    public function __construct(private CourseService $courseService) {}

    public function getCourseDetails(int $id): JsonResponse
    {
        // 1. Fetch the data securely
        $course = $this->courseService->getCourseDetails($id);

        // 2. Return the envelope and let the Resource format the payload
        return response()->json([
            'status' => true,
            'message' => 'course details retrieved successfully!',
            'data' => new CourseDetailsResource($course)
        ]);
    }
}