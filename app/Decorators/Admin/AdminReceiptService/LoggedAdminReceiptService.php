<?php

namespace App\Decorators\Admin\AdminReceiptService;

use App\Interfaces\Admin\AdminReceiptServiceInterface;
use App\Models\RegistrationReceipt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Logged(Base) over the receipt send side — no cache (spec §4.5). A receipt list the
 * counter collects against must never lag the receipt that was just raised.
 */
class LoggedAdminReceiptService implements AdminReceiptServiceInterface
{
    public function __construct(private AdminReceiptServiceInterface $innerService) {}

    public function index(int $branchId): Collection
    {
        return $this->innerService->index($branchId);
    }

    public function send(int $branchId, array $data): RegistrationReceipt
    {
        try {
            $receipt = $this->innerService->send($branchId, $data);
            // The enrolment this landed against is the fact worth keeping: the request
            // names a student and a course in free text, and a receipt raised against the
            // wrong enrolment is a money error. Ids only — the body carries names.
            Log::info("[AdminReceiptService] Raised registration receipt #{$receipt->id} against student_course {$receipt->student_course_id} at Branch ID: {$branchId}");

            return $receipt;
        } catch (\Exception $e) {
            // The 422 for an ambiguous or unmatched name lands here, and it is the
            // refusal a secretary will report as "the system lost my receipt".
            Log::error("[AdminReceiptService] FAILED to raise a registration receipt at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
