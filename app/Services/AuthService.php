<?php

namespace App\Services;

use App\Interfaces\AuthServiceInterface;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Override;

class AuthService implements AuthServiceInterface{
    #[Override]
    public function login(array $credentials): ?string
    {
        //1-The Auth Attempt 
        if (!Auth::attempt($credentials)){
            return null;
        }

        //2-Fetch The Authenticated User
        /** @var \App\Models\User $user */
        $user=Auth::user();

        //3-Checking if the user is active 
        if(!$user->is_active){
            Auth::logout();
            return null;
        }

        // 4. Generate and return the Sanctum Bearer token
        return $user->createToken('auth_token')->plainTextToken;
    }

    #[Override]
    public function logout(): bool
    {
        /** @var \App\Models\User $user */
        $user=Auth::user();

        if($user && $user->currentAccessToken()){
            //Tell Intelephense exactly what class this token actually is
            /** @var \Laravel\Sanctum\PersonalAccessToken $token */
            $token = $user->currentAccessToken();

            $token->delete();

            return true;
        }

        return false;
    }
}