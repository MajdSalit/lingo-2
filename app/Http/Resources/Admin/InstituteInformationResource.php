<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstituteInformationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'instituteName' => $this->name,
            'address' => $this->address,
            'email' => $this->email,
            'mobileNumber' => $this->phone,
            'landlineNumber' => $this->landline_number,
            'description' => $this->description,
            'actions' => ['updateInstituteUrl' => url('/api/updateInstituteInformation')],
        ];
    }
}
