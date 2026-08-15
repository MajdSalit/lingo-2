<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The treasury log a student payment produced — the receipt the cashier hands over.
 * Shaped like TreasuryTransactionResource so a payment and a manual voucher read the
 * same way on the client.
 */
class StudentPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->executedBy?->user;

        return [
            'id' => $this->id,
            // The enrolment the payment was credited to. source_type is the literal
            // 'student_course'; there is no morph map, so it is not resolved here.
            'enrolment_id' => $this->source_id !== null ? (int) $this->source_id : null,
            // The other vouchers written by the same tender, and empty for the ordinary
            // single-voucher payment. A payment that settles a fine AND the course fee
            // writes one voucher per treasury category, and this row is only one of
            // them: every field above describes this voucher alone, so without this key
            // a 500,000 tender against a 375,000 fine answers `total_amount_syp_new:
            // 125000` and nothing points at the missing 375,000.
            //
            // One extra query per payment response, which is one response per tender —
            // this Resource is never used for a collection.
            'related_voucher_ids' => $this->relatedTenderIds(),
            'category' => $this->category,
            'description' => $this->description,
            'total_amount_syp_new' => (float) $this->amount,
            'payments_breakdown' => [
                'usd' => (float) $this->paid_usd,
                'syp_new' => (float) $this->paid_syp_new,
            ],
            'rate_used' => $this->rate_used !== null ? (float) $this->rate_used : null,
            'date' => $this->created_at?->toDateString(),
            'created_by' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
        ];
    }
}
