<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SendRegistrationReceiptRequest;
use App\Http\Resources\Admin\AdminReceiptResource;
use App\Interfaces\Admin\AdminReceiptServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The two Registration-receipt endpoints of the Admin "Finanace" contract (spec §5.5).
 *
 * The Accountant collects on these rows; this is the send side. `send` addresses the
 * student and the course by NAME, and an ambiguous name is a 422 with nothing written —
 * see AdminReceiptService::matchEnrolment().
 */
class AdminReceiptController extends Controller
{
    public function __construct(private AdminReceiptServiceInterface $receipts) {}

    public function index(Request $request): JsonResponse
    {
        $receipts = $this->receipts->index($this->branchId($request));

        return response()->json([
            'status' => true,
            'message' => 'Registration receipts retrieved successfully.',
            // `items` and nothing else. The contract example is invalid JSON — a trailing
            // comma where a `pagination` block was presumably deleted — and the valid
            // reading carries no pagination (spec §8 item 7).
            'data' => [
                'items' => AdminReceiptResource::collection($receipts),
            ],
        ]);
    }

    public function send(SendRegistrationReceiptRequest $request): JsonResponse
    {
        $receipt = $this->receipts->send($this->branchId($request), $request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Registration receipt sent successfully.',
            'data' => new AdminReceiptResource($receipt),
        ]);
    }

    /**
     * The InstituteController::branchId() pattern, reused rather than reinvented.
     * `users` has no branch_id — the branch comes from the employee profile.
     */
    private function branchId(Request $request): int
    {
        $branchId = $request->user()->employee?->branch_id;

        abort_if($branchId === null, 403, 'Your account is not linked to a branch.');

        return $branchId;
    }
}
