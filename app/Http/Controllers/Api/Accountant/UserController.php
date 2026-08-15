<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreateEmployeeRequest;
use App\Http\Resources\Accountant\StaffUserResource;
use App\Interfaces\Admin\EmployeeServiceInterface;
use Illuminate\Http\JsonResponse;

/**
 * The one deliberate reuse in the Accountant API: creating a staff member is the
 * same work whoever asks, so this leans on the Admin EmployeeService and its
 * request rather than growing a parallel Accountant service.
 */
class UserController extends Controller
{
    public function __construct(private readonly EmployeeServiceInterface $employeeService) {}

    public function index(): JsonResponse
    {
        // Branch-scoped by the BelongsToBranch global scope on Employee.
        $staff = $this->employeeService->getAllStaff();

        return response()->json([
            'status' => true,
            'message' => 'Staff users retrieved successfully.',
            'data' => StaffUserResource::collection($staff),
        ], 200);
    }

    public function store(CreateEmployeeRequest $request): JsonResponse
    {
        $this->employeeService->createEmployee($request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Staff user created successfully.',
            'data' => null,
        ], 201);
    }
}
