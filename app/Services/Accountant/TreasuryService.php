<?php

namespace App\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\TreasuryClosure;
use App\Models\UsdBanknoteSerial;
use App\Services\AuditLogger;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Override;

class TreasuryService implements TreasuryServiceInterface
{
    /**
     * The audit writer is DEFAULTED, and the default is the very class the container
     * would inject. A dozen unit tests build this service by hand — `new
     * TreasuryService(new ExchangeRateService)` — and a required parameter would have
     * rewritten every one of them for no behavioural gain. Laravel resolves a
     * class-typed parameter through make() regardless of the default, so the binding,
     * the decorators and the tests all end up with a real writer.
     */
    public function __construct(
        private readonly ExchangeRateServiceInterface $exchangeRateService,
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    #[Override]
    public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // MainTreasuryLog uses BelongsToBranch, so the branch filter is already applied
        // and $branchId is deliberately not used as a where() here. It is part of the
        // signature so the caching decorator can key on it — without that, two branches
        // asking the same question share one cache entry and see each other's vouchers.
        $query = MainTreasuryLog::with('executedBy.user')->latest('id');

        if (! empty($filters['date'])) {
            $query->whereDate('created_at', $filters['date']);
        }

        if (! empty($filters['type']) && $filters['type'] !== 'all') {
            $query->where('transaction_type', $filters['type']);
        }

        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q->where('title', 'like', $term)
                ->orWhere('description', 'like', $term)
                ->orWhere('category', 'like', $term));
        }

        return $query->paginate($perPage);
    }

    #[Override]
    public function dailyStats(int $branchId, string $date): array
    {
        $income = TreasuryLogType::INCOME->value;
        $expense = TreasuryLogType::EXPENSE->value;

        $today = MainTreasuryLog::whereDate('created_at', $date);

        return [
            'cash_balance_syp_new' => (float) MainTreasury::sum('balance'),
            'today_income_syp_new' => (float) (clone $today)->where('transaction_type', $income)->sum('amount'),
            'today_expenses_syp_new' => (float) (clone $today)->where('transaction_type', $expense)->sum('amount'),
            'fine_income_syp_new' => (float) (clone $today)->where('transaction_type', $income)
                ->where('category', TreasuryCategory::FINES->value)->sum('amount'),
        ];
    }

    #[Override]
    public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $usd = (float) ($data['paid_usd'] ?? 0);
        $sypNew = (float) ($data['paid_syp_new'] ?? 0);

        // The FormRequest enforces min:0, but other Accountant features call record()
        // directly and bypass it. A negative leg would drive the drawer the wrong way
        // and forge a debit out of a credit.
        if ($usd < 0 || $sypNew < 0) {
            throw ValidationException::withMessages([
                'amount' => 'A treasury voucher cannot carry a negative amount. Use a reversing entry instead.',
            ]);
        }

        // currentRate() falls back to 1.0 so read paths never divide by zero, but as a
        // MULTIPLIER in a write that fallback is silently catastrophic: $100 would book
        // as 100 SYP-new instead of 1,500,000, and rate_used would record 1.00, so the
        // receipt reads as self-consistent and the error is undetectable afterwards.
        // Guard the write, not the fallback — a pure-SYP voucher still needs no rate.
        if ($usd > 0 && $this->exchangeRateService->current() === null) {
            throw ValidationException::withMessages([
                'paid_usd' => 'No exchange rate has been set. A USD payment cannot be recorded until an administrator sets the rate.',
            ]);
        }

        $rate = $this->exchangeRateService->currentRate();

        // Callers reach record() two ways: through the FormRequest, which hands over a
        // string, and directly from other Accountant features, which may hand over the
        // enum instance. Normalise once, here, and use $type for BOTH the persisted
        // value and the direction comparison below — a strict === against an enum
        // instance is false, which would book income into the drawer as an expense
        // while the stored row still read 'income'.
        $type = $data['transaction_type'] instanceof \BackedEnum
            ? $data['transaction_type']->value
            : $data['transaction_type'];

        // `amount` is the SYP-new-equivalent total. The two legs are kept alongside it
        // so a receipt can show what actually crossed the counter.
        $amount = ($usd * $rate) + $sypNew;

        return DB::transaction(function () use ($branchId, $employeeId, $data, $type, $rate, $usd, $sypNew, $amount) {
            $treasury = MainTreasury::withoutGlobalScope('branch')
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $log = MainTreasuryLog::create([
                'branch_id' => $branchId,
                'treasury_id' => $treasury->id,
                'employee_id' => $employeeId,
                'transaction_type' => $type,
                'amount' => $amount,
                'paid_usd' => $usd,
                'paid_syp_new' => $sypNew,
                'rate_used' => $rate,
                'category' => $data['category'] ?? null,
                'title' => $data['title'] ?? null,
                'description' => $data['description'] ?? '',
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                // Set only by a caller writing the second leg of one tender; every
                // other voucher stands alone and leaves it null.
                'tender_parent_id' => $data['tender_parent_id'] ?? null,
            ]);

            $treasury->balance += $type === TreasuryLogType::INCOME->value
                ? $amount
                : -$amount;
            $treasury->save();

            foreach ($data['banknotes'] ?? [] as $note) {
                UsdBanknoteSerial::create([
                    'treasury_log_id' => $log->id,
                    'student_id' => $data['student_id'] ?? null,
                    'serial_number' => $note['serial_number'],
                    'denomination' => $note['denomination'],
                ]);
            }

            // Inside this transaction and at the end of it: a voucher that rolls back
            // must not leave a line claiming the drawer moved. record() swallows its own
            // failures, so it cannot roll the voucher back in the other direction.
            $this->audit->record(
                AuditAction::RECORD_TRANSACTION->value,
                'TreasuryTransactions',
                (string) $log->id,
                [
                    'branch_id' => $branchId,
                    'transaction_type' => $type,
                    'amount' => $amount,
                    'category' => $data['category'] ?? null,
                ],
            );

            return $log;
        });
    }

    #[Override]
    public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog
    {
        return DB::transaction(function () use ($logId, $employeeId, $reason) {
            $original = MainTreasuryLog::findOrFail($logId);

            if (MainTreasuryLog::where('reversal_of_id', $logId)->exists()) {
                throw ValidationException::withMessages([
                    'transaction' => 'This transaction has already been reversed.',
                ]);
            }

            $flipped = $original->transaction_type->value === TreasuryLogType::INCOME->value
                ? TreasuryLogType::EXPENSE->value
                : TreasuryLogType::INCOME->value;

            // ---- CANONICAL LOCK ORDER: enrolment -> fines -> treasury --------------
            // Every money path in this role takes its row locks in that order, and this
            // call is the first two thirds of it. Give the student back what the payment
            // credited them, inside this same transaction and under the same row locks
            // recordPayment() takes: restoring only the drawer left the receivable and
            // the cash permanently divergent, the notes handed back over the counter
            // while student_course.paid still said the student had paid them.
            //
            // This USED TO SIT BELOW the treasury lock, which inverted the order
            // recordPayment() uses (enrolment, then fines, then the treasury inside
            // record()). A payment and a reversal for the same student in the same branch
            // then each held the row the other was waiting on, and InnoDB broke the cycle
            // by killing one with SQLSTATE 40001 — a 500 on a rolled-back money movement,
            // for the commonest use of reversal there is: reverse the mis-keyed payment,
            // then take it again. DO NOT move it back below the lock. The hoist is free:
            // $shortfall is not read until the description is assembled, and
            // reverseStudentCredit() never touches the treasury.
            $shortfall = $this->reverseStudentCredit($original);

            $treasury = MainTreasury::withoutGlobalScope('branch')
                ->lockForUpdate()
                ->findOrFail($original->treasury_id);

            // main_treasury_logs.description is varchar(255) while reversal_reason
            // validates to 1000 characters, so something has to give. It is the REASON
            // that gets cut, never the note.
            //
            // The note is the only record ANYWHERE that a reversal could not be fully
            // absorbed — there is no column for it — and the old "append only when the
            // column can hold it" guard silently discarded it whenever the reason ran
            // past ~187 characters, which is precisely when a human was explaining
            // something worth keeping. Capping the reason keeps both.
            //
            // The no-note path is capped for a blunter reason: passed through whole, a
            // reason of 256..1000 characters aborts the INSERT under MySQL strict mode
            // (SQLSTATE 22001) and rolls back an otherwise legitimate reversal, leaving
            // the drawer wrong and the cashier looking at a 500.
            $note = $shortfall ?? '';
            $description = Str::limit($reason, max(0, 255 - mb_strlen($note)), '').$note;

            $reversal = MainTreasuryLog::create([
                'branch_id' => $original->branch_id,
                'treasury_id' => $original->treasury_id,
                'employee_id' => $employeeId,
                'transaction_type' => $flipped,
                'amount' => $original->amount,
                'paid_usd' => $original->paid_usd,
                'paid_syp_new' => $original->paid_syp_new,
                'rate_used' => $original->rate_used,
                'category' => $original->category,
                'title' => 'Reversal of #'.$original->id,
                'description' => $description,
                'source_type' => $original->source_type,
                'source_id' => $original->source_id,
                'reversal_of_id' => $original->id,
            ]);

            $treasury->balance += $flipped === TreasuryLogType::INCOME->value
                ? $original->amount
                : -$original->amount;
            $treasury->save();

            // The contract's own example of an audit line (spec §2.3). The entity is the
            // voucher that was REVERSED, not the reversing one — that is the id an
            // auditor asking "who undid this?" already has in front of them.
            $this->audit->record(
                AuditAction::REVERSE_TRANSACTION->value,
                'TreasuryTransactions',
                (string) $original->id,
                [
                    'reversal_id' => $reversal->id,
                    'amount' => (float) $original->amount,
                    'reason' => $reason,
                ],
            );

            return $reversal;
        });
    }

    /**
     * Undo the student-side effect of the voucher being reversed.
     *
     * Only the two vouchers recordPayment() writes are undone — an INCOME voucher
     * against `student_course` carrying COURSE_FEES or FINES, with cash on it. A voucher
     * under a different source_type, with a null source_id, an expense, or a free-text
     * category a cashier typed moves the drawer and leaves the student's side alone,
     * which is right for all of them: nothing on the student's side was moved when they
     * were written either.
     *
     * KNOWN EXCEPTIONS — THREE vouchers whose counterparty side WAS moved when they were
     * written, so for these the premise above is false and reversing leaves the two sides
     * disagreeing. All three are described here, not fixed: whether a reversal should
     * unwind them is an owner decision that has not been made, exactly like the
     * commission below, and changing any of them silently would misstate money.
     *
     * 1. The fine LEVY. adjust() writes a zero-cash INCOME voucher against the enrolment
     *    AND creates the student_fines row that IS the receivable. Reversing that voucher
     *    returns early at the `$amount <= 0` guard below, so the drawer entry is reversed
     *    and THE FINE SURVIVES: the accountant sees the levy reversed and the student
     *    still owes it. Nothing else cancels it either — no path in this API deletes a
     *    StudentFine row, soft-deleted though the model is.
     *
     * 2. The instructor PAYOUT. AccountantPayrollService::payout() writes an EXPENSE
     *    voucher under source_type `teachers` and flips every approved TeacherPayroll row
     *    in the window to `paid`. Reversing it refunds the drawer and returns at the
     *    source_type guard below, so the payroll rows still read `paid` — and
     *    submitForApproval() picks up `draft` only, so a row left `paid` against money
     *    that came back can never re-enter the approval ladder.
     *
     * 3. The payroll ADVANCE approval. AccountantPayrollService::actionAdvance() writes an
     *    EXPENSE voucher under source_type `payroll_advances` and sets the advance to
     *    `approved`. Reversing it refunds the drawer and leaves the advance `approved`,
     *    and actionAdvance()'s own guard then refuses to re-action anything that is not
     *    `pending` — the advance ends up approved, unpaid and unactionable.
     *
     * Runs inside reverse()'s transaction and takes the same lockForUpdate() on the
     * enrolment and then its fines that recordPayment() takes — same rows, and
     * deliberately the same ORDER, which is why reverse() calls this BEFORE it locks the
     * treasury. A reversal therefore cannot interleave with a concurrent payment for the
     * same student and lose one of the two writes, nor deadlock against one.
     *
     * DELIBERATELY does NOT reverse the collection commission written to
     * employee_ledgers: whether a cashier keeps commission on money later handed back is
     * a policy question for the repo owner, not a defect to be fixed silently.
     *
     * Returns a human-readable note when the ledger could not absorb the whole reversal
     * — the caller appends it to the reversal's description rather than driving a
     * balance negative.
     */
    private function reverseStudentCredit(MainTreasuryLog $original): ?string
    {
        $type = $original->transaction_type instanceof TreasuryLogType
            ? $original->transaction_type->value
            : $original->transaction_type;

        if ($original->source_type !== 'student_course'
            || $original->source_id === null
            || $type !== TreasuryLogType::INCOME->value) {
            return null;
        }

        $amount = round((float) $original->amount, 2);

        // A fine levy is an INCOME voucher against the enrolment carrying no cash. No
        // cash was credited, so there is no cash to take back — but the student_fines row
        // adjust() wrote alongside it is deliberately NOT removed here. See the KNOWN
        // EXCEPTION above: reversing a levy leaves the fine standing.
        if ($amount <= 0) {
            return null;
        }

        $category = $original->category;

        if ($category !== TreasuryCategory::COURSE_FEES->value && $category !== TreasuryCategory::FINES->value) {
            return null;
        }

        // withoutGlobalScope('branch') because reverse() is also reachable outside a
        // request context, where the scope has no employee to read a branch from and
        // would find nothing. The voucher itself was already fetched under the scope, so
        // the branch check has been made; the enrolment is the one that voucher names.
        $enrolment = StudentCourse::withoutGlobalScope('branch')
            ->where('id', $original->source_id)
            ->lockForUpdate()
            ->first();

        if ($enrolment === null) {
            return null;
        }

        if ($category === TreasuryCategory::FINES->value) {
            return $this->reverseFineCredit((int) $enrolment->id, $amount);
        }

        $paid = round((float) $enrolment->paid, 2);
        $enrolment->paid = round(max(0, $paid - $amount), 2);
        $enrolment->save();

        // Clamped at zero rather than driven negative: a negative `paid` would read as a
        // credit balance everywhere it is summed.
        return $amount > $paid
            ? ' [note: only '.$paid.' of '.$amount.' could be taken back off the enrolment]'
            : null;
    }

    /**
     * Un-allocate reversed fine cash, newest fine first.
     *
     * recordPayment() allocates oldest-first and fills each fine before moving on, so
     * unwinding from the newest end is the exact inverse of the most recent payment.
     * There is no per-voucher allocation record to consult — allocation is a running
     * total on student_fines.paid_amount — so this is the closest correct inverse
     * available.
     */
    private function reverseFineCredit(int $enrolmentId, float $amount): ?string
    {
        $fines = StudentFine::withoutGlobalScope('branch')
            ->where('student_course_id', $enrolmentId)
            ->where('paid_amount', '>', 0)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get();

        $left = $amount;

        foreach ($fines as $fine) {
            if ($left <= 0) {
                break;
            }

            $take = round(min($left, (float) $fine->paid_amount), 2);

            if ($take <= 0) {
                continue;
            }

            $fine->paid_amount = round((float) $fine->paid_amount - $take, 2);
            $fine->save();

            $left = round($left - $take, 2);
        }

        return $left > 0
            ? ' [note: '.$left.' of '.$amount.' had no settled fine left to take it back from]'
            : null;
    }

    #[Override]
    public function close(int $branchId, int $employeeId, array $data): TreasuryClosure
    {
        $income = TreasuryLogType::INCOME->value;
        $expense = TreasuryLogType::EXPENSE->value;
        $date = $data['closure_date'];

        $logs = MainTreasuryLog::where('treasury_id', $data['treasury_id'])
            ->whereDate('created_at', $date);

        $expected = (float) (clone $logs)->where('transaction_type', $income)->sum('amount')
                  - (float) (clone $logs)->where('transaction_type', $expense)->sum('amount');

        $actual = (float) $data['actual_syp_new'];

        $closure = TreasuryClosure::create([
            'branch_id' => $branchId,
            'treasury_id' => $data['treasury_id'],
            'employee_id' => $employeeId,
            'closure_date' => $date,
            'expected_syp_new' => $expected,
            'actual_syp_new' => $actual,
            'discrepancy' => $actual - $expected,   // negative means the drawer is short
            'notes' => $data['notes'] ?? null,
            'is_locked' => true,
        ]);

        // No DB::transaction() to sit inside — a closure is one insert — so the line goes
        // straight after it. The ordering property still holds: an insert that throws
        // never reaches this statement.
        $this->audit->record(
            AuditAction::CLOSE_TREASURY->value,
            'TreasuryClosures',
            (string) $closure->id,
            [
                'treasury_id' => $data['treasury_id'],
                'closure_date' => $date,
                'expected_syp_new' => $expected,
                'actual_syp_new' => $actual,
                'discrepancy' => $actual - $expected,
            ],
        );

        return $closure;
    }

    /**
     * {@inheritDoc}
     *
     * Nothing is written, deliberately: closing the drawer is `close()`, which stores the
     * discrepancy and locks the day. This answers the question a cashier asks BEFORE
     * that, while the notes are still in their hand and a recount is free.
     *
     * The comparison is in USD because that is what the count is. `main_treasuries.balance`
     * is the SYP-new-EQUIVALENT total: it folds every USD payment through whatever rate
     * applied on the day it was taken, so comparing a counted note total against it would
     * report a discrepancy on any branch whose rate has moved. The countable figure is the
     * USD legs of the branch's own vouchers, income less expense.
     *
     * All-time, not one day's takings: the signature carries no date, and the question is
     * what is in the drawer NOW.
     */
    #[Override]
    public function verifyClosure(float $countedUsd, int $branchId): array
    {
        $income = TreasuryLogType::INCOME->value;
        $expense = TreasuryLogType::EXPENSE->value;

        // withoutGlobalScope('branch') with an explicit predicate rather than relying on
        // the scope: record() and reverse() are both reachable outside a request, and a
        // figure the cashier is about to compare against a physical count must come from
        // the branch that was named, not from whoever happens to be authenticated.
        $logs = MainTreasuryLog::withoutGlobalScope('branch')->where('branch_id', $branchId);

        $systemUsd = round(
            (float) (clone $logs)->where('transaction_type', $income)->sum('paid_usd')
            - (float) (clone $logs)->where('transaction_type', $expense)->sum('paid_usd'),
            2
        );

        $counted = round($countedUsd, 2);
        // Negative means the drawer is SHORT — the same sign convention close() stores.
        $difference = round($counted - $systemUsd, 2);

        return [
            'branch_id' => $branchId,
            'system_balance_usd' => $systemUsd,
            'counted_usd' => $counted,
            'difference_usd' => $difference,
            // Compared with a tolerance rather than ===: both sides are floats summed out
            // of decimal columns, and an exact test on a float would call a matching
            // drawer mismatched over a rounding artefact nobody can count.
            'result' => abs($difference) < 0.005 ? 'matched' : 'mismatched',
        ];
    }

    #[Override]
    public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // usd_banknote_serials has no branch_id; it reaches its branch through the log,
        // which is scoped, so the whereHas applies the accountant's branch for us.
        // $branchId is unused here for the same reason as transactions(): it exists so
        // the caching decorator can key on it.
        $query = UsdBanknoteSerial::query()
            ->with(['student.user', 'treasuryLog'])
            ->whereHas('treasuryLog')
            ->latest('id');

        if (! empty($filters['serial_number'])) {
            $query->where('serial_number', 'like', '%'.$filters['serial_number'].'%');
        }

        if (! empty($filters['student_id'])) {
            $query->where('student_id', $filters['student_id']);
        }

        return $query->paginate($perPage);
    }
}
