<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The receiving branch's assertion that a waybill arrived —
 * `POST /shipments/receipts/confirm` (spec §2.10).
 *
 * Addressed by TRACKING NUMBER, not by shipment id, and that is the whole shape of the
 * endpoint: a clerk is typing a number off a paper waybill which may reach the counter
 * before the shipment row exists. So the number is required and everything else is free
 * text, none of it validated against a table — `destinationBranch` may name a place with
 * no `branches` row here, and the point of the record is what was read off the paper.
 *
 * No branch is accepted: the confirming branch is the authenticated employee's.
 *
 * Body keys are camelCase, matching the phase's contract idiom; responses stay snake_case.
 */
class ConfirmShipmentReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'trackingNo' => ['required', 'string', 'max:255'],
            'destinationBranch' => ['nullable', 'string', 'max:255'],
            'carrier' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
