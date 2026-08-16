<?php

namespace App\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\RegistrationReceiptStatus;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\RegistrationReceiptServiceInterface;
use App\Models\RegistrationReceipt;
use App\Models\StudentCourse;
use App\Services\Accountant\Concerns\RefusesCancelledCurrency;
use App\Services\AuditLogger;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * The registration collection queue (spec §2.5).
 *
 * Two decisions shape the whole class.
 *
 * 1. **It does not take money itself.** Collection hands the payment to
 *    StudentFinanceService::recordPayment(), which credits `student_course.paid`, spills
 *    onto unsettled fines and books the voucher through TreasuryService::record() — the
 *    exchange-rate guard, the negative-amount guard, the drawer lock and the canonical
 *    enrolment → fines → treasury order all come with it. A second cash path here would
 *    be a second definition of what a student has paid.
 * 2. **Collection is strict-match.** Anything other than `required_now_usd` exactly is a
 *    400 with the contract's message. A queue whose amounts drift from what was asked
 *    for is a queue nobody can reconcile against the enrolments underneath it.
 */
class RegistrationReceiptService implements RegistrationReceiptServiceInterface
{
    // The §2.2 refusal, shared with every other service that takes cash.
    use RefusesCancelledCurrency;

    /**
     * The contract's 400 body, verbatim: "the amount received does not exactly match the
     * amount due". One of the Arabic strings the CDC pins — do not paraphrase it.
     */
    private const AMOUNT_MISMATCH_MESSAGE = 'المبلغ المستلم لا يطابق المبلغ المطلوب دفعه بالضبط';

    /**
     * The BASE payment service, not the interface.
     *
     * Deliberate, and the one place in this API that reaches past a binding. collect()
     * wraps the payment in its own transaction, and CachedStudentFinanceService bumps its
     * version counter IMMEDIATELY rather than in DB::afterCommit — its docblock says so,
     * and says the invariant holds only while no decorated method is called from inside
     * someone else's open transaction. Resolving the interface here would break exactly
     * that: the counter would be published while this transaction was still uncommitted,
     * and a concurrent reader would repopulate the cache from pre-commit state and serve
     * it for the full hour.
     *
     * Nothing is lost by going direct. The audit line lives in the base service, and the
     * three version counters this operation owes are bumped by THIS service's own Cached
     * decorator (spec §5), which is where a caller would look for them anyway.
     */
    public function __construct(
        private readonly StudentFinanceService $studentFinance,
        // Defaulted to the class the container would inject anyway, matching every other
        // Accountant service — a class-typed parameter is still resolved through make().
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function index(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        $query = RegistrationReceipt::query()
            ->with(['studentCourse.student.user', 'studentCourse.course'])
            ->where('branch_id', $branchId)
            // By id, not created_at: two receipts issued in the same second would
            // otherwise come back in engine order and page 2 could repeat page 1's row.
            ->latest('id');

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['search'])) {
            // Escaped, then wrapped: a student typed with a % or an _ is a name, not a
            // wildcard, and LIKE would otherwise widen the page silently.
            $term = '%'.addcslashes((string) $filters['search'], '%_\\').'%';

            // Grouped, not chained: an ungrouped orWhere would escape the branch
            // predicate above and put another branch's queue on the page.
            $query->where(fn ($q) => $q
                ->where('code', 'like', $term)
                ->orWhereHas('studentCourse.student', fn ($s) => $s
                    ->where('student_code', 'like', $term))
                ->orWhereHas('studentCourse.student.user', fn ($u) => $u
                    ->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)));
        }

        return $query->paginate($perPage);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function collect(int $receiptId, array $data, int $branchId, int $employeeId): RegistrationReceipt
    {
        // The cancelled currency, first and outside the transaction: nothing has been
        // written yet, so a refusal here costs no rollback (spec §2.2).
        $this->refuseCancelledCurrency($data);

        $received = (float) ($data['amountUSD'] ?? 0);

        // Written from the call site because a DB::transaction guard is inert under test
        // — RefreshDatabase already holds one, so a missing wrapper still passes.
        return DB::transaction(function () use ($receiptId, $data, $branchId, $employeeId, $received) {
            // The receipt is locked FIRST and is the only lock this method takes for
            // itself; recordPayment() below takes the enrolment, the fines and the
            // treasury in that order, so the full order is receipt → enrolment → fines →
            // treasury and nothing else in the codebase locks a receipt at all. The lock
            // is what stops two clerks collecting the same instalment twice — the status
            // check underneath it is only meaningful while the row is held.
            $receipt = RegistrationReceipt::query()->whereKey($receiptId)->lockForUpdate()->firstOrFail();

            // Fenced to the caller's own branch (spec §4.1), before anything is written.
            if ((int) $receipt->branch_id !== $branchId) {
                throw AccountantApiException::forbidden(
                    'Unauthorized. You may only collect receipts issued at your own branch.'
                );
            }

            if ($receipt->status !== RegistrationReceiptStatus::PENDING) {
                // 409 rather than 400: the body is fine and the caller is allowed to do
                // this — the row is simply in a state that no longer permits it, which
                // is the shape the supply-request and shipment guards already use.
                throw AccountantApiException::conflict(
                    "This receipt is already {$receipt->status->value} and cannot be collected again."
                );
            }

            // ---- STRICT MATCH (spec §2.5) -------------------------------------------
            // Compared as fixed-point STRINGS, not as floats. required_now_usd arrives
            // from a decimal(15,2) column and the body's figure arrives as a JSON number,
            // so `===` between two doubles is a comparison between two different
            // roundings of the same cents. number_format pins both to the cent, which is
            // the unit the receipt is actually denominated in.
            if ($this->cents($received) !== $this->cents((float) $receipt->required_now_usd)) {
                throw AccountantApiException::badRequest(self::AMOUNT_MISMATCH_MESSAGE);
            }

            $enrolment = StudentCourse::withoutGlobalScope('branch')
                ->whereKey($receipt->student_course_id)
                ->firstOrFail();

            // Through the payment path, never into the treasury directly (spec §2.5 and
            // §2.3). USD only: the receipt is denominated in dollars and strict equality
            // across two currencies at a moving rate is not equality.
            $log = $this->studentFinance->recordPayment(
                (int) $enrolment->student_id,
                $branchId,
                $employeeId,
                [
                    'paid_usd' => $received,
                    'paid_syp_new' => 0,
                    'description' => "Registration instalment — receipt {$receipt->code}",
                    'banknotes' => $data['banknotes'] ?? [],
                ],
            );

            // recordPayment() credits the student's LATEST live enrolment, which is the
            // right rule for a counter payment and the wrong one here: a student who has
            // since enrolled in a second course would have this receipt's money credited
            // to that one instead. The voucher names the enrolment it credited, so the
            // mismatch is checkable rather than assumed — and the throw rolls the whole
            // payment back rather than booking it against the wrong course.
            if ((int) $log->source_id !== (int) $receipt->student_course_id) {
                throw AccountantApiException::conflict(
                    'This receipt is not against the student\'s current enrolment. '
                    .'Take the payment on the student directly, then cancel the receipt.'
                );
            }

            $receipt->paid_amount_usd = round((float) $receipt->paid_amount_usd + $received, 2);
            // Collected, even when paid_amount_usd is still short of total_amount_usd:
            // the receipt is a request for ONE instalment and it leaves the queue once
            // that instalment is in the drawer. What is still owed on the course is the
            // enrolment's business, and remaining_usd reports it without holding the row
            // open (spec §2.5).
            $receipt->status = RegistrationReceiptStatus::COLLECTED;
            $receipt->treasury_log_id = $log->id;
            $receipt->collected_by = $employeeId;
            $receipt->collected_at = now();

            if (array_key_exists('notes', $data) && $data['notes'] !== null) {
                $receipt->notes = $data['notes'];
            }

            $receipt->save();

            // Keyed on the RECEIPT: "what happened to receipt REC-2026-101?" is the
            // question this trail has to answer. The payment has its own record_payment
            // line and the voucher its own record_transaction line, both already written
            // by the call above.
            $this->audit->record(
                AuditAction::COLLECT_RECEIPT->value,
                'RegistrationReceipts',
                (string) $receipt->id,
                [
                    'branch_id' => $branchId,
                    'student_course_id' => (int) $receipt->student_course_id,
                    'required_now_usd' => (float) $receipt->required_now_usd,
                    'received_usd' => $received,
                    'treasury_log_id' => $log->id,
                ],
            );

            return $receipt->load(['studentCourse.student.user', 'studentCourse.course']);
        });
    }

    /** One money figure as a fixed-point string, so two of them compare by the cent. */
    private function cents(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
