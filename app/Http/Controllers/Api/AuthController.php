<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Interfaces\AuthServiceInterface;
use Illuminate\Http\JsonResponse;

class AuthController extends Controller
{
    public function __construct(private readonly AuthServiceInterface $authService) {}

    public function login(LoginRequest $request): JsonResponse
    {
        // The form request already validated the email and password
        $token = $this->authService->login($request->validated());

        // handle failure
        if (! $token) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid email or password.',
                'token' => null,
            ], 401); // 401 Unauthorized
        }

        // Handle Success (Strictly adhering to your Frontend CDC)
        return response()->json([
            'status' => true,
            'message' => 'user logged in successfully!',
            'token' => $token,
        ], 200);
    }

    public function logout()
    {
        $this->authService->logout();

        // Handle Success (Strictly adhering to your Frontend CDC)
        return response()->json([
            'status' => true,
            'message' => 'token destroyed successfully!',
        ], 200);
    }

    public function register(Request $request){

    }
}
