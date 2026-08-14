<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\BookSessionRequest;
use App\Http\Requests\Student\GetInstructorScheduleRequest;
use App\Http\Requests\Student\GetSessionInstructorsRequest;
use App\Http\Resources\Student\BookedSessionResource;
use App\Http\Resources\Student\SessionInstructorResource;
use App\Interfaces\Student\StudentSessionServiceInterface;
use App\Models\Course;
use App\Traits\ResolvesStudentContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentSessionServiceInterface $sessionService) {}

    public function booked(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Booked sessions retrieved successfully.',
            'data' => [
                'sessions' => BookedSessionResource::collection(
                    $this->sessionService->getBookedSessions($student->id)
                ),
            ],
        ], 200);
    }

    public function instructors(GetSessionInstructorsRequest $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $courseId = (int) $request->validated()['course_id'];
        $instructors = $this->sessionService->getCourseInstructors($courseId);

        return response()->json([
            'status' => true,
            'message' => 'Available instructors retrieved successfully.',
            'data' => [
                'course_id' => $courseId,
                'course_title' => Course::withoutGlobalScopes()->find($courseId)?->course_name,
                'instructors' => SessionInstructorResource::collection($instructors),
            ],
        ], 200);
    }

    public function instructorSchedule(GetInstructorScheduleRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Instructor availability retrieved successfully.',
            'data' => $this->sessionService->getInstructorSchedule(
                (int) $request->validated()['instructor_id'],
                $this->resolveStudentBranchId($student)
            ),
        ], 200);
    }

    public function book(BookSessionRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        try {
            $reservation = $this->sessionService->bookSession($student->id, $request->validated());
        } catch (ModelNotFoundException) {
            return $this->notEnrolledResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Booking created successfully.',
            'data' => [
                'booking' => new BookedSessionResource(
                    $reservation->load(['lessonPlan.teacher.employee.user', 'studentCourse.course'])
                ),
            ],
        ], 201);
    }
}
