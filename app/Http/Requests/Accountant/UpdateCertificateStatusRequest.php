<?php

namespace App\Http\Requests\Accountant;

use App\Enums\CertificateRequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCertificateStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // pending | paid | received | cancelled. The collection calls the last state
        // 'delivered'; 'received' is this project's spelling, it is what the enum and
        // the column store, and it is what this endpoint accepts.
        return [
            'status' => ['required', Rule::in(CertificateRequestStatus::values())],
        ];
    }
}
