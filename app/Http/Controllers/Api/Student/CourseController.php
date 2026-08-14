<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\BookAppointmentRequest;
use App\Http\Requests\Student\GetCourseDetailsRequest;
use App\Http\Requests\Student\RenewCourseRequest;
use App\Http\Resources\Student\CompletedCourseResource;
use App\Http\Resources\Student\CourseAttendanceResource;
use App\Http\Resources\Student\CourseLibraryFileResource;
use App\Http\Resources\Student\EnrolledCourseResource;
use App\Interfaces\Student\StudentCourseServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentCourseServiceInterface $courseService) {}

    public function myCourses(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'My enrolled courses retrieved successfully.',
            'data' => EnrolledCourseResource::collection($this->courseService->getMyCourses($student->id)),
        ], 200);
    }

    public function completed(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Completed courses retrieved successfully.',
            'data' => [
                'courses' => CompletedCourseResource::collection(
                    $this->courseService->getCompletedCourses($student->id)
                ),
            ],
        ], 200);
    }

    public function details(GetCourseDetailsRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        try {
            $details = $this->courseService->getCourseDetails(
                $student->id, (int) $request->validated()['course_id']
            );
        } catch (ModelNotFoundException) {
            return response()->json([
                'status' => false,
                'message' => 'You are not enrolled in this course.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Course details retrieved successfully.',
            'follow_up' => true,                                  // TODO: Calculate dynamically later
            'data' => [
                'attendance' => CourseAttendanceResource::collection($details['attendance']),
                'library' => [
                    'documents' => CourseLibraryFileResource::collection($details['documents']),
                    'audio_recordings' => CourseLibraryFileResource::collection($details['audio']),
                ],
            ],
        ], 200);
    }

    public function bookAppointment(BookAppointmentRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $this->courseService->enrol($student->id, (int) $request->validated()['course_id']);

        return response()->json([
            'status' => true,
            'message' => 'Enrolled in course successfully.',
        ], 201);
    }

    public function renew(RenewCourseRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        try {
            $this->courseService->requestRenewal($student->id, (int) $request->validated()['course_id']);
        } catch (ModelNotFoundException) {
            return $this->notEnrolledResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Course subscription renewed successfully.',
        ], 201);
    }
}
