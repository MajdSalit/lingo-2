<?php

namespace App\Services;

use App\Interfaces\AuthServiceInterface;
use App\Models\User;
use App\Notifications\NewDeviceLoginAlert;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Override;

class AuthService implements AuthServiceInterface
{
    #[Override]
    public function login(array $data): ?string
    {
        // trying to authenticate based on the password and email provided from the user
        if (! Auth::attempt(['email' => $data['email'], 'password' => $data['password']])) {
            return null;
        }
        // getting the user
        /** @var User $user */
        $user = Auth::user();

        // checking if the user is active before the actuall login
        if (! $user->is_active) {
            Auth::logout();

            return null;
        }

        // constructing the token name
        $tokenName = $data['device_name'].' | '.$data['device_uuid'];

        // finding old tokens for the same device and deleting them
        $user->tokens()->where('device_id', $data['device_uuid'])->delete();

        // creating a new access token for the user
        $newAccessToken = $user->createToken($data['device_name']);

        // Injecting the device uuuid to the personal access tokens table
        $newAccessToken->accessToken->forceFill([
            'device_id' => $data['device_uuid'],
        ])->save();

        // notifying the user of the login
        $user->notify(new NewDeviceLoginAlert(
            $data['device_name'],
            now()->format('Y-m-d H:i:s')
        ));

        // returning the token
        return $newAccessToken->plainTextToken;
    }

    #[Override]
    public function logout(): bool
    {
        /** @var User $user */
        $user = Auth::user();

        if ($user && $user->currentAccessToken()) {
            // Tell Intelephense exactly what class this token actually is
            /** @var PersonalAccessToken $token */
            $token = $user->currentAccessToken();

            $token->delete();

            return true;
        }

        return false;
    }
}
