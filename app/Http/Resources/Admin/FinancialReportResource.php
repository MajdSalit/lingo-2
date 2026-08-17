<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One month of the financial report (spec §5.3).
 *
 * The resource wraps an array, not a model: there is no monthly table — the row is
 * computed from `main_treasury_logs` in ReportsService.
 *
 * `reportId` is synthesised as `fin-YYYYMM`; it is a stable handle for a month, not a
 * key into anything.
 */
class FinancialReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Carbon $period */
        $period = $this->resource['period'];

        return [
            'reportId' => 'fin-'.$period->format('Ym'),
            'month' => $period->format('F Y'),
            'revenue' => (float) $this->resource['revenue'],
            'expenses' => (float) $this->resource['expenses'],
            'profit' => (float) $this->resource['profit'],
            // SYP always. The contract example says USD; spec §1 decision 9 overrides it.
            'currency' => 'SYP',
        ];
    }
}
