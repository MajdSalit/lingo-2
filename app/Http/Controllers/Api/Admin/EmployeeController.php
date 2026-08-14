<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreateEmployeeRequest;
use App\Http\Resources\Admin\StaffResource;
use App\Interfaces\Admin\EmployeeServiceInterface;
use Illuminate\Http\JsonResponse;

class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeServiceInterface $employeeService) {}

    public function createEmployee(CreateEmployeeRequest $request): JsonResponse
    {
        // caling the service function and validating the request
        $this->employeeService->createEmployee($request->validated());

        // returning success message
        return response()->json([
            'status' => true,
            'message' => 'user has been created successfully!',
        ], 201);
    }

    public function getAllStaff(): JsonResponse
    {
        $staff = $this->employeeService->getAllStaff();

        return response()->json([
            'status' => true,
            'message' => 'Staff retrieved successfully',
            'data' => StaffResource::collection($staff),
        ], 200);
    }
}
