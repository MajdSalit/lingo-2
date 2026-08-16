<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ExportReportRequest;
use App\Interfaces\Accountant\FinancialReportServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class FinancialReportController extends Controller
{
    public function __construct(
        private readonly FinancialReportServiceInterface $reportService,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        if (! $branchId = $request->user()->employee?->branch_id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Your account is not linked to a branch.',
            ], 403);
        }

        [$start, $end] = $this->window($request);

        return response()->json([
            'status' => true,
            'message' => 'Financial summary retrieved successfully.',
            'data' => $this->reportService->summary($branchId, $start, $end),
        ], 200);
    }

    /**
     * Cross-branch on purpose, and so open to any authenticated accountant — the only
     * read in this API that is not confined to the caller's own branch.
     */
    public function comparison(Request $request): JsonResponse
    {
        [$start, $end] = $this->window($request);

        return response()->json([
            'status' => true,
            'message' => 'Branch comparison retrieved successfully.',
            'data' => $this->reportService->branchComparison($start, $end),
        ], 200);
    }

    /**
     * Where the branch's income came from over a window (endpoint 19). The caller's own
     * branch, like the summary above it — this is that branch's drawer.
     */
    public function revenueSources(Request $request): JsonResponse
    {
        if (! $branchId = $request->user()->employee?->branch_id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Your account is not linked to a branch.',
            ], 403);
        }

        [$start, $end] = $this->window($request);

        return response()->json([
            'status' => true,
            'message' => 'Revenue sources retrieved successfully.',
            'data' => $this->reportService->revenueSources($branchId, $start, $end),
        ], 200);
    }

    /**
     * Income and expenses month by month, oldest first, ending on the current partial
     * month (endpoint 20).
     */
    public function monthlyBreakdown(Request $request): JsonResponse
    {
        if (! $branchId = $request->user()->employee?->branch_id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Your account is not linked to a branch.',
            ], 403);
        }

        // Validated rather than clamped silently: `months` reaches a cache key, and a
        // caller sending junk deserves a 422 rather than a chart of a length they did not
        // ask for. The service clamps as well, because it is also called directly.
        $request->validate([
            'months' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Monthly breakdown retrieved successfully.',
            'data' => $this->reportService->monthlyBreakdown($branchId, $request->integer('months', 6)),
        ], 200);
    }

    public function export(ExportReportRequest $request): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Report export queued successfully.',
            'data' => $this->reportService->export($request->validated()),
        ], 200);
    }

    /**
     * The reporting window, defaulting to the current month when the caller names
     * neither end. Normalised to Y-m-d here rather than in the service, so the cache key
     * cannot be split in two by '2026-08-01' and '2026-8-1' asking the same question.
     */
    private function window(Request $request): array
    {
        // Validated before parsing: Carbon::parse('yesterday-ish') throws, and an
        // unhandled InvalidFormatException is a 500 where the caller deserves a 422.
        $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $start = $request->filled('start_date')
            ? Carbon::parse($request->string('start_date')->toString())
            : now()->startOfMonth();

        $end = $request->filled('end_date')
            ? Carbon::parse($request->string('end_date')->toString())
            : now()->endOfMonth();

        return [$start->toDateString(), $end->toDateString()];
    }
}
