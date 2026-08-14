<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\Student\FacultyMemberResource;
use App\Http\Resources\Student\FeaturedCourseResource;
use App\Http\Resources\Student\StudentLanguageResource;
use App\Http\Resources\Student\StudentWorkingHoursResource;
use App\Interfaces\Admin\WorkingHoursServiceInterface;
use App\Interfaces\Student\StudentCatalogServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(
        private readonly StudentCatalogServiceInterface $catalogService,
        // Reused rather than duplicated: the Admin service already reads operating_hours
        // and is already decorated and cached under working_hours_{branchId}.
        private readonly WorkingHoursServiceInterface $workingHoursService,
    ) {}

    public function featuredCourses(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        // A student with no enrolment has no branch yet; they still get to browse.
        $branchId = $this->resolveStudentBranchId($student);

        return response()->json([
            'status' => true,
            'message' => 'Featured courses retrieved successfully.',
            'data' => FeaturedCourseResource::collection(
                $this->catalogService->getFeaturedCourses($branchId)
            ),
        ], 200);
    }

    public function faculty(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Faculty members retrieved successfully.',
            'data' => FacultyMemberResource::collection(
                $this->catalogService->getFacultyMembers($this->resolveStudentBranchId($student))
            ),
        ], 200);
    }

    public function languages(Request $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        // No branch is resolved here on purpose: a student belongs to no branch, so the
        // catalogue is institute-wide and each language names the branches teaching it.
        return response()->json([
            'status' => true,
            'message' => 'Languages retrieved successfully.',
            'data' => StudentLanguageResource::collection($this->catalogService->getLanguages()),
        ], 200);
    }

    public function workingHours(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        if (! $branchId = $this->resolveStudentBranchId($student)) {
            return $this->notEnrolledResponse();
        }

        $hours = $this->workingHoursService->getWorkingHours($branchId);
        $open = $hours->where('is_closed', false);

        return response()->json([
            'status' => true,
            'message' => 'Institute working hours retrieved successfully.',
            'data' => [
                // The headline pair the UI shows above the weekly table.
                'working_hours' => [
                    'start' => substr((string) $open->min('open_hour'), 0, 5),
                    'end' => substr((string) $open->max('close_hour'), 0, 5),
                ],
                'weekly_schedule' => StudentWorkingHoursResource::collection($hours),
            ],
        ], 200);
    }
}
