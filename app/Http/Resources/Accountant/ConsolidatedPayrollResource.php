<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps the array consolidated() hands back. The service already shapes each row, so
 * this exists to pin the envelope's key set rather than to re-derive anything.
 */
class ConsolidatedPayrollResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sheet = $this->resource;

        return [
            'month' => (int) $sheet['month'],
            'year' => (int) $sheet['year'],
            'approval_status' => $sheet['approval_status'],
            'staff' => $sheet['staff'],
            'teachers' => $sheet['teachers'],
            'totals' => [
                'staff_net_pay_syp_new' => array_sum(array_column($sheet['staff'], 'net_pay_syp_new')),
                'teachers_net_salary_syp_new' => array_sum(array_column($sheet['teachers'], 'net_salary_syp_new')),
            ],
        ];
    }
}
