<?php

namespace App\Http\Requests\Accountant;

use App\Enums\ShipmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One rung of the ladder.
 *
 * Every value of the enum is accepted here, including `pending` — which is never a legal
 * destination. That is on purpose: whether a move is allowed depends on the row's current
 * status, which validation cannot see, so the ladder is enforced in the service and
 * answers the contract's 400 (spec §4.2). Rejecting `pending` here would answer 422 for
 * one backwards move and 400 for every other, for the same mistake.
 */
class UpdateShipmentStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(ShipmentStatus::values())],
        ];
    }
}
