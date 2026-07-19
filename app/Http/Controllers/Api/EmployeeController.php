<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateEmployeeRequest;
use app\Interfaces\EmployeeServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
}
