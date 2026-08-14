<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PersonalInformationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'firstName' => $this->first_name,
            'lastName' => $this->last_name,
            'email' => $this->email,
            'phoneNumber' => $this->phone_number,
            'avatarUrl' => $this->profile_image,
            'actions' => [
                'updateProfileUrl' => url('/api/updatePersonalInformation'),
                'updateAvatarUrl' => url('/api/updateAvatar'),
                // No change-password route exists — the OTP flow is out of scope, but the
                // contract lists this key, so the URL string is emitted as documented.
                'changePasswordUrl' => url('/api/changePassword'),
            ],
        ];
    }
}
