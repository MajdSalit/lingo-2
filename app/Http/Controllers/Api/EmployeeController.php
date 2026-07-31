<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateEmployeeRequest;
use App\Http\Resources\StaffResource;
use app\Interfaces\AdminInterfaces\EmployeeServiceInterface;
use Illuminate\Http\JsonResponse;

class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeServiceInterface $employeeService){}

    public function createUser(CreateEmployeeRequest $request):JsonResponse
    {
        //caling the service function and validating the request 
        $this->employeeService->createEmployee($request->validated());
        //returning success message
        return response()->json([
            'status' => true,
            'message' => 'user has been created successfully!'
        ], 201);
    }

    public function getAllStaff(): JsonResponse
    {
        $staff = $this->employeeService->getAllStaff();

        return response()->json([
            'status'  => true,
            'message' => 'Staff retrieved successfully',
            'data'    => StaffResource::collection($staff)
        ], 200);
    }
}
