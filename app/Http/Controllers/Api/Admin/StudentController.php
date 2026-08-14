<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BlacklistStudentRequest;
use App\Http\Requests\Admin\CreateStudentNoteRequest;
use App\Http\Resources\Admin\StudentDetailsResource;
use App\Http\Resources\Admin\StudentResource;
use App\Interfaces\Admin\StudentServiceInterface;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class StudentController extends Controller
{
    public function __construct(private StudentServiceInterface $studentService) {}

    public function getAllStudent(): JsonResponse
    {
        // Fetch 8 students per page (as per the CDC)
        $paginatedStudents = $this->studentService->getAllStudentsPaginated(8);

        // Laravel's ResourceCollection will automatically generate the 'data', 'meta', and 'links' format!
        $resourceCollection = StudentResource::collection($paginatedStudents)->response()->getData(true);

        return response()->json([
            'status' => true,
            'message' => 'Students retrieved successfully',
            'data' => $resourceCollection['data'],
            'meta' => [
                'current_page' => $resourceCollection['meta']['current_page'],
                'last_page' => $resourceCollection['meta']['last_page'],
                'per_page' => $resourceCollection['meta']['per_page'],
                'total' => $resourceCollection['meta']['total'],
            ],
        ], 200);
    }

    public function getStudentDetails(int $id): JsonResponse
    {
        // 1. Fetch the data using our optimized Service
        $student = $this->studentService->getStudentDetails($id);

        // 2. Return the exact JSON structure the CDC demands
        return response()->json([
            'status' => true,
            'message' => 'Student details retrieved successfully.',
            'data' => new StudentDetailsResource($student),
        ], 200);
    }

    public function blacklist(BlacklistStudentRequest $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();

        // 1. Defensively check if the authenticated user has an employee profile
        if (! $user->employee) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Only employees can perform this action.',
            ], 403);
        }

        // 2. Query the roles table via the role_user pivot table.
        // Ensure 'admin' matches the exact string casing in your database (e.g., 'Admin' vs 'admin').
        if (! $user->roles()->where('name', 'admin')->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Admin privileges are required to blacklist a student.',
            ], 403);
        }

        // 3. Both checks passed, proceed with business logic
        $adminId = $user->employee->id;

        $this->studentService->blacklistStudent($id, $adminId, $request->validated('reason'));

        return response()->json([
            'status' => true,
            'message' => 'Student blacklisted successfully.',
        ], 200);
    }

    public function storeNote(CreateStudentNoteRequest $request, int $id): JsonResponse
    {
        // Extract the admin's employee ID securely from the authenticated token
        $adminId = $request->user()->employee->id;

        // Pass the validated 'note' string to the service
        $this->studentService->addNoteToStudent($id, $adminId, $request->validated('note'));

        // Return the exact CDC response
        return response()->json([
            'status' => true,
            'message' => 'Student note created successfully.',
        ], 200); // 201 Created is also acceptable, but 200 matches your CDC
    }
}
