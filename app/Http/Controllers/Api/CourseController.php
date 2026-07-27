<?php

namespace App\Http\Controllers\Api;


use App\Http\Controllers\Controller;
use App\Http\Resources\CourseDetailsResource;
use App\Interfaces\AdminInterfaces\CourseServiceInterface;
use Illuminate\Http\JsonResponse;

class CourseController extends Controller
{
    public function __construct(private CourseServiceInterface $courseService) {}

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