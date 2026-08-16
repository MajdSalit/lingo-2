<?php

namespace App\Services\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\AuditAction;
use App\Enums\CertificateRequestStatus;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\Branch;
use App\Models\EmployeeLedger;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentBlacklist;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\StudentSessionReservation;
use App\Models\User;
use App\Services\Accountant\Concerns\RefusesCancelledCurrency;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Override;

class StudentFinanceService implements StudentFinanceServiceInterface
{
    // The §2.2 refusal, shared with every other service that takes cash.
    use RefusesCancelledCurrency;

    /**
     * $audit is defaulted to the class the container would inject anyway: the unit tests
     * build this service by hand and a required parameter would have rewritten every one
     * of them. A class-typed parameter is still resolved through make(), so the bound
     * pipeline gets the container's instance and the default is only ever a fallback.
     */
    public function __construct(
        private readonly TreasuryServiceInterface $treasuryService,
        private readonly ExchangeRateServiceInterface $exchangeRateService,
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    /**
     * The student's live enrolment: the newest row that has not been withdrawn.
     *
     * $lock takes a row lock for the caller's transaction. Every write path must pass
     * it: `paid` is a running total read-then-written, so two cashiers taking payments
     * for the same student at once would otherwise both read the same balance, both
     * pass the overpayment check, and the second save would overwrite the first — the
     * drawer would hold both notes while the ledger recorded one. SQLite compiles the
     * lock away to nothing, so CI is unaffected.
     */
    private function activeEnrolment(int $studentId, bool $lock = false): StudentCourse
    {
        // StudentCourse uses BelongsToBranch, so this is already the accountant's branch.
        return StudentCourse::where('student_id', $studentId)
            ->whereNull('withdrawn_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->latest('id')
            ->firstOr(function () {
                throw ValidationException::withMessages([
                    'student' => 'This student has no active enrolment at your branch.',
                ]);
            });
    }

    /**
     * Correlated sub-selects over student_fines, as raw SQL rather than a query-builder
     * subquery, for two reasons.
     *
     * First, dues() needs the same expression in BOTH the select list (so the transform
     * can read it back without an N+1) and the WHERE clause (so the status filter runs
     * in SQL before paginate(), which is the whole point of the existing design — a
     * select alias is not referenceable from WHERE in standard SQL). Second, a raw
     * string carries no bindings, and paginate()'s count query drops select bindings
     * while keeping the where ones; a bound subquery in the select list would therefore
     * desynchronise the two.
     *
     * No branch predicate: a fine is always written with its enrolment's branch_id, and
     * the outer query is already branch-scoped by BelongsToBranch, so filtering again
     * inside the correlated subquery would be redundant. Only deleted_at is honoured —
     * StudentFine is soft-deleted, and a withdrawn fine is not a receivable.
     */
    /** Public because FinancialReportService sums it; see REMAINING_SQL below. */
    public const FINE_OUTSTANDING_SQL = '(select coalesce(sum(sf.amount - sf.paid_amount), 0) '
        .'from student_fines sf where sf.student_course_id = student_course.id and sf.deleted_at is null)';

    private const FINE_PAID_SQL = '(select coalesce(sum(sf.paid_amount), 0) '
        .'from student_fines sf where sf.student_course_id = student_course.id and sf.deleted_at is null)';

    /**
     * What is still owed, fee and fines together.
     *
     * THE definition of a student's debt for the whole Accountant API. dues() filters on
     * it, outstandingFor() reproduces it row-at-a-time for the gates, and
     * FinancialReportService SUMs it for the receivables figure in summary() and
     * branchComparison() — which is why it is public. A report that computed
     * `total_price - paid` instead would silently drop every unpaid fine and disagree
     * with the dues list it is supposed to total up.
     */
    public const REMAINING_SQL = '(student_course.total_price - student_course.paid + '
        .self::FINE_OUTSTANDING_SQL.')';

    /** Everything the student has handed over against this enrolment, fee and fines together. */
    private const PAID_TOTAL_SQL = '(student_course.paid + '.self::FINE_PAID_SQL.')';

    /**
     * Everything this enrolment has been asked for, fee and fines together.
     *
     * Both fine sums, not just the outstanding one: a fine that has been PAID was still
     * charged, and leaving it out would make the summary's charged figure fall as money
     * came in. It is dues()'s per-row `total_charged` expressed in SQL, so
     * charged - collected == outstanding by construction rather than by coincidence.
     */
    private const TOTAL_CHARGED_SQL = '(student_course.total_price + '
        .self::FINE_OUTSTANDING_SQL.' + '.self::FINE_PAID_SQL.')';

    #[Override]
    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $query = StudentCourse::with(['student.user', 'course.language', 'course.level'])
            // Fines are no longer folded into total_price, so the two sums travel with
            // every row. Selected once, in SQL, so the transform below costs no queries.
            ->select('student_course.*')
            ->selectRaw(self::FINE_OUTSTANDING_SQL.' as fines_outstanding')
            ->selectRaw(self::FINE_PAID_SQL.' as fines_paid')
            ->whereNull('withdrawn_at')
            ->latest('id');

        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->whereHas('student.user', fn ($q) => $q
                ->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('phone_number', 'like', $term));
        }

        if (! empty($filters['language_id'])) {
            $query->whereHas('course', fn ($q) => $q->where('language_id', $filters['language_id']));
        }

        // Filtered in SQL, BEFORE paginate(), so total_items and total_pages count the
        // rows the caller actually gets. Filtering the derived attribute after paginating
        // instead made pagination describe the unfiltered set: ?status=unpaid returned a
        // short or empty page while matching rows sat on pages the metadata never
        // admitted existed. payment_status is a function of two columns, so it is
        // expressible as a comparison between them.
        if (! empty($filters['status'])) {
            // Expressed against the two SQL constants rather than the bare columns, so
            // an unsettled fine keeps a fully-paid course out of ?status=paid. The three
            // arms mirror the match() below exactly, term for term — if they drift, the
            // list says one thing and each row's label says another.
            $query->where(function ($q) use ($filters) {
                match ($filters['status']) {
                    'paid' => $q->whereRaw(self::REMAINING_SQL.' <= 0'),
                    'partial' => $q->whereRaw(self::PAID_TOTAL_SQL.' > 0')
                        ->whereRaw(self::REMAINING_SQL.' > 0'),
                    // The second clause mirrors the precedence in the match() below, where
                    // 'paid' wins over 'unpaid'. A zero-fee enrolment has paid = 0 AND
                    // remaining = 0; without it that row would be listed under
                    // ?status=unpaid while the response body labelled it 'paid'.
                    'unpaid' => $q->whereRaw(self::PAID_TOTAL_SQL.' <= 0')
                        ->whereRaw(self::REMAINING_SQL.' > 0'),
                    // Anything else (notably 'all') filters nothing, matching how
                    // TreasuryService::transactions() treats type=all.
                    default => $q,
                };
            });
        }

        $page = $query->paginate($perPage);

        // Derived, not stored: remaining and status are always a function of the two
        // columns, so storing them would create a third thing that can go stale.
        $page->getCollection()->transform(function (StudentCourse $row) {
            $finesOutstanding = (float) ($row->fines_outstanding ?? 0);
            $finesPaid = (float) ($row->fines_paid ?? 0);

            // total_price is the course fee alone again; what the student owes overall
            // is the fee plus every unsettled fine. total_charged and paid_total are
            // exposed so the Resource can report a figure that matches remaining_amount
            // — reporting total_price here would make fee - paid != remaining.
            $totalCharged = (float) $row->total_price + $finesOutstanding + $finesPaid;
            $paidTotal = (float) $row->paid + $finesPaid;
            $remaining = $totalCharged - $paidTotal;

            $row->setAttribute('total_charged', $totalCharged);
            $row->setAttribute('paid_total', $paidTotal);
            $row->setAttribute('remaining_amount', $remaining);
            $row->setAttribute('payment_status', match (true) {
                $remaining <= 0 => 'paid',
                $paidTotal > 0 => 'partial',
                default => 'unpaid',
            });

            return $row;
        });

        return $page;
    }

    #[Override]
    public function register(int $branchId, int $employeeId, array $data): Student
    {
        return DB::transaction(function () use ($branchId, $employeeId, $data) {
            $user = User::create([
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone_number' => $data['phone_number'] ?? null,
                'password' => Hash::make($data['password'] ?? Str::random(16)),
                'is_active' => true,
            ]);

            $student = Student::create([
                'user_id' => $user->id,
                'student_code' => 'STU-'.now()->year.'-'.str_pad((string) $user->id, 5, '0', STR_PAD_LEFT),
                'residence_area_id' => $data['residence_area_id'] ?? null,
            ]);

            StudentCourse::create([
                'student_id' => $student->id,
                'course_id' => $data['course_id'],
                'branch_id' => $branchId,
                'start_date' => $data['start_date'] ?? now()->toDateString(),
                'paid' => 0,
                'total_price' => $data['total_fee_syp_new'],
                'due_date' => $data['due_date'] ?? null,
            ]);

            if (! empty($data['initial_payment_syp_new']) || ! empty($data['initial_payment_usd'])) {
                $this->recordPayment($student->id, $branchId, $employeeId, [
                    'paid_syp_new' => $data['initial_payment_syp_new'] ?? 0,
                    'paid_usd' => $data['initial_payment_usd'] ?? 0,
                    'banknotes' => $data['banknotes'] ?? [],
                ]);
            }

            return $student->load('user');
        });
    }

    #[Override]
    public function recordPayment(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $rate = $this->exchangeRateService->currentRate();
        $usd = (float) ($data['paid_usd'] ?? 0);
        $sypNew = (float) ($data['paid_syp_new'] ?? 0);
        $amount = ($usd * $rate) + $sypNew;

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A payment must be greater than zero.']);
        }

        $branch = Branch::withoutGlobalScope('branch')->findOrFail($branchId);
        $banknotes = $data['banknotes'] ?? [];
        $hundreds = collect($banknotes)->where('denomination', 100)->count();

        if ($branch->require_100_dollar_serial && $usd >= 100 && $hundreds === 0) {
            throw ValidationException::withMessages([
                'banknotes' => 'A serial number is required for every $100 note at this branch.',
            ]);
        }

        return DB::transaction(function () use ($branchId, $employeeId, $data, $usd, $sypNew, $amount, $rate, $banknotes, $studentId) {
            // Read the balance inside the transaction, under the lock, so the value the
            // overpayment check trusts is the value the credit below writes back.
            $enrolment = $this->activeEnrolment($studentId, lock: true);

            // Locked alongside the enrolment and for the same reason: paid_amount is a
            // running total read here and written below, so two cashiers taking cash for
            // the same student would otherwise both see the fine as unsettled and both
            // allocate against it.
            $fines = StudentFine::where('student_course_id', $enrolment->id)
                ->whereColumn('paid_amount', '<', 'amount')
                ->orderBy('id')          // oldest first
                ->lockForUpdate()
                ->get();

            $fineOutstanding = round((float) $fines->sum(fn (StudentFine $fine) => $fine->outstanding), 2);
            $feeOutstanding = round((float) $enrolment->total_price - (float) $enrolment->paid, 2);
            $remaining = round($fineOutstanding + $feeOutstanding, 2);

            if ($amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => "This payment exceeds the outstanding balance of {$remaining}.",
                ]);
            }

            // ---- the split -------------------------------------------------------
            // Fines first, then the fee. The tender arrives as two currency legs but
            // record() prices them itself, so the split has to be expressed in legs
            // rather than in one SYP-new figure.
            $fineTarget = min($amount, $fineOutstanding);

            if ($fineTarget <= 0) {
                $fineUsd = 0.0;
                $fineSyp = 0.0;
            } elseif ($fineTarget >= $amount) {
                // The fines swallow the whole tender: hand both legs over untouched
                // rather than reconstructing them, so no rounding can creep in on the
                // commonest case of all — a student paying exactly their fine.
                $fineUsd = $usd;
                $fineSyp = $sypNew;
            } else {
                // SYP-new goes to the fine first, so a USD note only has to be split
                // when the fine is larger than all the SYP-new tendered.
                $fineSyp = min($sypNew, $fineTarget);
                $fineUsd = $usd > 0 && $rate > 0
                    ? min($usd, round(($fineTarget - $fineSyp) / $rate, 2))
                    : 0.0;
            }

            // Taken as remainders, never recomputed: the two legs then sum to exactly
            // what was tendered, so the drawer moves by the tender and not by a figure
            // that rounding has drifted away from it.
            $feeUsd = round($usd - $fineUsd, 2);
            $feeSyp = round($sypNew - $fineSyp, 2);

            // A physical note cannot be split across two vouchers, so every serial
            // attaches to one of them: the fee voucher when it carries USD, otherwise
            // the fine voucher. The note stays traceable to the student and the day
            // either way, which is what the $100 rule is actually for.
            $serialsOnFee = $feeUsd > 0;

            $fineLog = null;
            $feeLog = null;

            // Never a zero-amount voucher: only the side that actually holds cash is
            // written. A fine-free payment therefore still produces exactly one log,
            // exactly as before this task.
            //
            // The FEE voucher is written first so that it is the parent of the pair: it
            // is the one this method returns, so a caller holding the returned voucher
            // holds the head of the tender and can reach the other leg from it.
            if ($feeUsd > 0 || $feeSyp > 0) {
                $feeLog = $this->treasuryService->record($branchId, $employeeId, [
                    'transaction_type' => TreasuryLogType::INCOME->value,
                    'category' => TreasuryCategory::COURSE_FEES->value,
                    'title' => 'Student payment',
                    'description' => $data['description'] ?? "Payment for enrolment #{$enrolment->id}",
                    'paid_usd' => $feeUsd,
                    'paid_syp_new' => $feeSyp,
                    'source_type' => 'student_course',
                    'source_id' => $enrolment->id,
                    'student_id' => $studentId,
                    'banknotes' => $serialsOnFee ? $banknotes : [],
                ]);
            }

            if ($fineUsd > 0 || $fineSyp > 0) {
                $fineLog = $this->treasuryService->record($branchId, $employeeId, [
                    'transaction_type' => TreasuryLogType::INCOME->value,
                    'category' => TreasuryCategory::FINES->value,
                    'title' => 'Fine payment',
                    'description' => $data['description'] ?? "Fine payment for enrolment #{$enrolment->id}",
                    'paid_usd' => $fineUsd,
                    'paid_syp_new' => $fineSyp,
                    'source_type' => 'student_course',
                    'source_id' => $enrolment->id,
                    'student_id' => $studentId,
                    'banknotes' => $serialsOnFee ? [] : $banknotes,
                    // The link that makes the pair recoverable afterwards. Null when the
                    // tender had no fee half, so a fine-only payment stands alone.
                    'tender_parent_id' => $feeLog?->id,
                ]);
            }

            $booked = round((float) ($fineLog?->amount ?? 0) + (float) ($feeLog?->amount ?? 0), 2);

            // The authoritative overpayment gate. The check above ran on $amount, which
            // came from a currentRate() read taken before the transaction; record() makes
            // its own read, so a rate change landing between the two can book more than
            // the gate approved. Re-check the figure that was actually booked — the
            // throw rolls back both logs, the drawer balance and the serials with it.
            if ($booked > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => "This payment exceeds the outstanding balance of {$remaining}.",
                ]);
            }

            // ---- allocation ------------------------------------------------------
            // Driven by what was BOOKED, never by $fineTarget: if the rate moved between
            // the split and record()'s own read, the booked figure is the one the drawer
            // and the ledger actually hold. Each fine is capped at its own outstanding,
            // and whatever the fines cannot absorb joins the fee credit, so
            // allocated + feeCredit == booked always.
            $allocated = $this->allocateToFines($fines, (float) ($fineLog?->amount ?? 0));

            // ---- the rounding clamp ----------------------------------------------
            // $fineUsd is rounded to 2 dp, so the fine leg can be priced up to half a
            // cent — 75 SYP at a rate of 15,000 — BELOW what the split intended, and the
            // fee leg is over by exactly that much, because the two legs are taken as
            // remainders of one another and priced at the same rate.
            //
            // Measured: a 700,000 fee plus a 50,000 fine, tendered as exactly $50, left
            // the fine at 49,950/50,000 and the enrolment at 700,050/700,000. No money
            // was lost and every aggregate read zero — but the fine never reached
            // settled, and because remaining was 0 the next payment was refused as an
            // overpayment, so it could never be closed.
            //
            // The bound is the SURPLUS CASH ITSELF, not a tolerance figure: the fee is
            // credited at most what the fee is owed, and whatever is left over goes back
            // to the fines it was split off from, oldest first, each capped at its own
            // outstanding. So the clamp can only ever move ONE ROUNDING STEP, it moves
            // real cash the student handed over rather than forgiving a balance, and a
            // genuinely short tender — $3.33 against a 50,000 fine — produces no surplus,
            // leaves the fine open and stays payable later.
            $feeCredit = round($booked - $allocated, 2);
            $feeOwed = max(0.0, $feeOutstanding);

            if ($feeCredit > $feeOwed) {
                $allocated = round($allocated + $this->allocateToFines($fines, round($feeCredit - $feeOwed, 2)), 2);
                $feeCredit = round($booked - $allocated, 2);
            }

            // The running total moves in the same transaction as the logs, so the drawer
            // and the student ledger cannot disagree. allocated + feeCredit == booked
            // always, so the two sides of the split account for the tender exactly.
            $enrolment->paid = round((float) $enrolment->paid + $feeCredit, 2);

            if (! empty($data['new_due_date'])) {
                $enrolment->due_date = $data['new_due_date'];
            }

            $enrolment->save();

            if ($allocated > 0 && $fineLog !== null) {
                $this->payFineCommission($employeeId, $allocated, $fineLog, $enrolment);
            }

            // One tender, two vouchers, one return type. The fee voucher wins when there
            // is one, so a fine-free payment behaves exactly as it did before this task
            // and a pure fine payment returns its own voucher.
            //
            // The returned voucher still describes only its own half, because the shape
            // of this response is a contract a frontend is already built against. What
            // was added instead is a way OUT of it: the fine leg carries
            // tender_parent_id, so StudentPaymentResource can list the other voucher in
            // related_voucher_ids and receipt() can total the whole tender. Both logs
            // are on the statement, as before.
            $voucher = $feeLog ?? $fineLog;

            // Keyed on the STUDENT, not the voucher: withdraw_student and adjust_student
            // key the same way, so one entity_id answers "what has been done to student
            // 42?" across all three. The voucher ids are in the metadata, and the
            // treasury's own record_transaction line carries them as its entity.
            $this->audit->record(
                AuditAction::RECORD_PAYMENT->value,
                'Students',
                (string) $studentId,
                [
                    'amount_syp_new' => $amount,
                    'paid_usd' => $usd,
                    'paid_syp_new' => $sypNew,
                    'fee_voucher_id' => $feeLog?->id,
                    'fine_voucher_id' => $fineLog?->id,
                    'enrolment_id' => $enrolment->id,
                ],
            );

            return $voucher;
        });
    }

    /**
     * Spend cash on fines, oldest first, each capped at what it still owes; return what
     * was actually spent.
     *
     * The models are updated in place, so a second call sees the first call's work and
     * caps itself against the reduced outstanding — which is what lets the rounding
     * clamp reuse this without double-allocating.
     */
    private function allocateToFines(Collection $fines, float $cash): float
    {
        $allocated = 0.0;

        foreach ($fines as $fine) {
            if ($cash <= 0) {
                break;
            }

            $take = round(min($cash, $fine->outstanding), 2);

            if ($take <= 0) {
                continue;
            }

            $fine->paid_amount = round((float) $fine->paid_amount + $take, 2);
            $fine->save();

            $cash = round($cash - $take, 2);
            $allocated = round($allocated + $take, 2);
        }

        return $allocated;
    }

    /**
     * Credit the collecting employee for fine cash, per commission_rules.
     *
     * Deliberately total: if the rule row is missing the method returns silently. A
     * missing commission policy is a configuration gap, not a reason to refuse a
     * student's money and roll back the drawer.
     */
    private function payFineCommission(int $employeeId, float $fineCash, MainTreasuryLog $log, StudentCourse $enrolment): void
    {
        $rule = DB::table('commission_rules')
            ->where('trigger_action', 'fine.collected')
            ->whereNull('deleted_at')
            ->first();

        if ($rule === null) {
            return;
        }

        // The employee's own rate beats the default. value() returns null both when the
        // pivot row is absent and when it is present with a null override, and both mean
        // the same thing here, so the two cases need no distinguishing.
        $override = DB::table('employee_commission_rule')
            ->where('employee_id', $employeeId)
            ->where('commission_rule_id', $rule->id)
            ->value('override_value');

        $value = $override !== null ? (float) $override : (float) $rule->default_value;

        $commission = $rule->calculation_type === 'percentage'
            ? round($fineCash * $value / 100, 2)
            : round($value, 2);

        if ($commission <= 0) {
            return;
        }

        $enrolment->loadMissing('student.user');
        $user = $enrolment->student?->user;
        $name = $user ? trim("{$user->first_name} {$user->last_name}") : 'a student';

        EmployeeLedger::create([
            'employee_id' => $employeeId,
            'amount' => $commission,
            'description' => "Fine collection commission — {$name} (enrolment #{$enrolment->id})",
            // Snake case, matching main_treasury_logs.source_type. There is no morph map
            // in this application, so source() does not resolve these — same as every
            // other source_type already written ('student_course').
            'source_type' => 'main_treasury_log',
            'source_id' => $log->id,
        ]);
    }

    #[Override]
    public function adjust(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $enrolment = $this->activeEnrolment($studentId);
        $amount = (float) $data['amount_syp_new'];

        if ($data['type'] !== 'fine') {
            // The contract keeps a `discount` type in the request shape but the business
            // rule is fine-only, so anything else is refused rather than silently applied.
            throw ValidationException::withMessages([
                'type' => 'Only fines may be applied. Discounts are not permitted.',
            ]);
        }

        return DB::transaction(function () use ($enrolment, $branchId, $employeeId, $data, $amount, $studentId) {
            // ---- CANONICAL LOCK ORDER: enrolment -> fines -> treasury --------------
            // The fines row goes FIRST and the treasury voucher second, because that is
            // the order recordPayment() takes: it locks the enrolment, then takes
            // `SELECT ... FROM student_fines WHERE student_course_id = ? ... FOR UPDATE`,
            // and only then reaches main_treasuries inside record().
            //
            // This USED TO RUN THE OTHER WAY ROUND — record() first, then the insert. Since
            // record() opens a NESTED transaction, which is a savepoint and not a second
            // transaction, the main_treasuries X lock it takes was held until THIS outer
            // transaction committed, straddling the insert below. A concurrent payment for
            // the same student then held the fines range this insert needed while waiting
            // on the treasury row this one held. Confirmed against the running MySQL, not
            // reasoned about: the insert sat until ERROR 1205 "Lock wait timeout exceeded".
            // Worse than it looks on two counts — the server is REPEATABLE-READ, so the
            // payment's FOR UPDATE is a next-key GAP lock, and the probe blocked against a
            // student_course_id with NO FINES AT ALL. The window was every payment for that
            // student, not only students who already had fines. DO NOT reorder these two.
            //
            // The receivable itself. total_price is NOT touched: it means the course fee
            // and nothing else, so that the fine part of a later payment stays
            // identifiable — which is what makes fine income reportable and the
            // collection commission computable at all.
            //
            // treasury_log_id is null for the few statements between here and the stamp
            // below. That is not an intermediate-state hazard: it is invisible outside
            // this transaction, and statement() already renders a fine with a null
            // treasury_log_id through its unreached-fines loop.
            $fine = StudentFine::create([
                'branch_id' => $branchId,
                'student_course_id' => $enrolment->id,
                'treasury_log_id' => null,
                'amount' => $amount,
                'paid_amount' => 0,
                'reason' => $data['reason'],
                'issued_by' => $employeeId,
            ]);

            // A fine raises what the student owes; it is not cash in the drawer, so the
            // voucher carries both legs at zero and exists as the audit record of the
            // levy, not as income.
            $log = $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::INCOME->value,
                'category' => TreasuryCategory::FINES->value,
                'title' => 'Fine applied',
                'description' => $data['reason'],
                'paid_usd' => 0,
                'paid_syp_new' => 0,          // nothing crossed the counter yet
                'source_type' => 'student_course',
                'source_id' => $enrolment->id,
                'student_id' => $studentId,
            ]);

            $fine->treasury_log_id = $log->id;
            $fine->save();

            $this->audit->record(
                AuditAction::ADJUST_STUDENT->value,
                'Students',
                (string) $studentId,
                [
                    'type' => $data['type'],
                    'amount_syp_new' => $amount,
                    'reason' => $data['reason'],
                    'fine_id' => $fine->id,
                    'treasury_log_id' => $log->id,
                    'enrolment_id' => $enrolment->id,
                ],
            );

            return $log;
        });
    }

    #[Override]
    public function statement(int $studentId): array
    {
        $enrolment = $this->activeEnrolment($studentId);
        $enrolment->load(['student.user', 'course']);
        $user = $enrolment->student->user;

        // Keyed by the levy voucher, so the loop below can turn a zero-cash log back
        // into the charge it recorded without a query per row.
        $fines = StudentFine::where('student_course_id', $enrolment->id)->get();
        $finesByLog = $fines->whereNotNull('treasury_log_id')->keyBy('treasury_log_id');

        $finesCharged = (float) $fines->sum(fn (StudentFine $fine) => (float) $fine->amount);
        $finesPaid = (float) $fines->sum(fn (StudentFine $fine) => (float) $fine->paid_amount);

        $balance = -(float) $enrolment->total_price;

        $rows = [[
            'id' => null,
            // student_course.start_date is a date COLUMN but is not in StudentCourse::$casts,
            // so Eloquent hands back a plain string and the brief's `?->toDateString()`
            // fatals on it. Parsing here keeps the fix local: adding the cast to the model
            // would change the type of start_date for every other role reading it.
            'date' => $enrolment->start_date
                ? Carbon::parse($enrolment->start_date)->toDateString()
                : $enrolment->created_at?->toDateString(),
            'type' => 'initial_fee',
            'description' => 'Course fee — '.$enrolment->course?->course_name,
            'amount_syp_new' => -(float) $enrolment->total_price,
            'balance_syp_new' => $balance,
        ]];

        $logs = MainTreasuryLog::where('source_type', 'student_course')
            ->where('source_id', $enrolment->id)
            ->orderBy('id')
            ->get();

        // Which fines the loop below has already listed. A fine's treasury_log_id is
        // NULLABLE by design, so keying the rows off it alone left such a fine invisible
        // in `transactions` while $finesCharged still counted it in the header — the rows
        // and the totals disagreed. Anything left over is listed after the loop.
        $emittedFineIds = [];

        foreach ($logs as $log) {
            $paid = (float) $log->amount;

            // A zero-cash voucher is a fine LEVY. Before this task the charge already
            // sat inside total_price, so skipping the row was right; now the charge
            // lives on student_fines and the statement would silently lose it. The
            // fine's own cash arrives later as a separate FINES voucher with amount > 0
            // and is listed by the payment branch below, so nothing is counted twice:
            // the levy debits once here, the collection credits once there.
            if ($paid <= 0) {
                $fine = $finesByLog->get($log->id);

                if ($fine === null) {
                    continue;
                }

                $balance -= (float) $fine->amount;
                $emittedFineIds[] = $fine->id;

                $rows[] = [
                    'id' => $log->id,
                    'date' => $log->created_at?->toDateString(),
                    'type' => 'fine',
                    'description' => $fine->reason,
                    'amount_syp_new' => -(float) $fine->amount,
                    'balance_syp_new' => $balance,
                ];

                continue;
            }

            // Direction, not just the source. An `expense` voucher pointing at this
            // enrolment is money going back OUT over the counter — a reversal — so it
            // DEBITS the student's account exactly as the original credited it. Reading
            // source_type/source_id alone and never transaction_type made a reversal
            // shrink the debt: the student was handed their money back AND forgiven it,
            // and the header contradicted its own rows.
            $type = $log->transaction_type instanceof TreasuryLogType
                ? $log->transaction_type->value
                : $log->transaction_type;

            $signed = $type === TreasuryLogType::EXPENSE->value ? -$paid : $paid;

            $balance += $signed;

            $rows[] = [
                'id' => $log->id,
                'date' => $log->created_at?->toDateString(),
                'type' => $log->reversal_of_id ? 'reversal' : 'payment',
                'description' => $log->description,
                'amount_syp_new' => $signed,
                'balance_syp_new' => $balance,
                'receipt_number' => $log->id,
            ];
        }

        // The fines the loop could not reach through a voucher: a null treasury_log_id,
        // or a levy voucher written outside this enrolment's source_id. They are charges
        // the header already counts, so they are charges the rows must show.
        foreach ($fines->whereNotIn('id', $emittedFineIds)->sortBy('id') as $fine) {
            $balance -= (float) $fine->amount;

            $rows[] = [
                'id' => null,
                'date' => $fine->created_at?->toDateString(),
                'type' => 'fine',
                'description' => $fine->reason,
                'amount_syp_new' => -(float) $fine->amount,
                'balance_syp_new' => $balance,
            ];
        }

        // Fines are charges and their collections are payments, so both totals carry
        // them. Reporting total_price alone would leave the header inconsistent with
        // both the remaining balance and the closing balance of the rows above.
        return [
            'student_id' => $enrolment->student_id,
            'student_code' => $enrolment->student->student_code,
            'student_name' => trim("{$user->first_name} {$user->last_name}"),
            'total_fee_syp_new' => (float) $enrolment->total_price + $finesCharged,
            'total_paid_syp_new' => (float) $enrolment->paid + $finesPaid,
            'remaining_balance_syp_new' => ((float) $enrolment->total_price - (float) $enrolment->paid)
                + ($finesCharged - $finesPaid),
            'transactions' => $rows,
        ];
    }

    #[Override]
    public function receipt(int $treasuryLogId): array
    {
        $log = MainTreasuryLog::with(['executedBy.user', 'branch'])->findOrFail($treasuryLogId);

        // Not every voucher is a student payment. The findOrFail below reads source_id
        // as an enrolment id whatever wrote it, which is safe only while every other
        // voucher carries a null source_id — Task 7 adds more source_type values, and a
        // numeric source_id under one of them would print a confident, WRONG receipt: a
        // real student's name, code and course above another transaction's money.
        //
        // Refused explicitly rather than left to findOrFail's 404, which reads as "no
        // such receipt" and sends the cashier hunting for a voucher that is right there.
        if ($log->source_type !== 'student_course' || $log->source_id === null) {
            throw ValidationException::withMessages([
                'receipt' => "Voucher #{$log->id} is not a student payment, so it has no student receipt.",
            ]);
        }

        // Direction, checked separately, because the guard above cannot see it. A REVERSAL
        // copies source_type AND source_id from the payment it reverses, so it sails
        // through and prints: the student's name and code over a positive
        // total_amount_syp_new, for money that went OUT of the drawer. Handed to a student
        // that reads as a second payment; filed, it double-counts one. Anything else
        // booked out against an enrolment — a refund, a withdrawal settlement — is refused
        // for the same reason, worded for what it actually is.
        $type = $log->transaction_type instanceof TreasuryLogType
            ? $log->transaction_type->value
            : $log->transaction_type;

        if ($type !== TreasuryLogType::INCOME->value) {
            throw ValidationException::withMessages([
                'receipt' => $log->reversal_of_id !== null
                    ? "Voucher #{$log->id} is the reversal of payment #{$log->reversal_of_id}, not a "
                        .'payment, so it has no student receipt. Print the original instead.'
                    : "Voucher #{$log->id} pays money out, so it has no student receipt.",
            ]);
        }

        $enrolment = StudentCourse::with(['student.user', 'course'])->findOrFail($log->source_id);
        $student = $enrolment->student->user;
        $cashier = $log->executedBy?->user;

        // Every voucher of the tender this one belongs to, whichever leg was asked for.
        // A single-voucher payment yields a group of one, so the block below is present
        // and meaningful on every receipt rather than only on split ones.
        $legs = $log->tenderGroup();

        return [
            'receipt_number' => $log->id,
            'date' => $log->created_at?->toIso8601String(),
            'student_name' => trim("{$student->first_name} {$student->last_name}"),
            'student_code' => $enrolment->student->student_code,
            'course_title' => $enrolment->course?->course_name,
            'branch_name' => $log->branch?->name,
            'cashier_name' => $cashier ? trim("{$cashier->first_name} {$cashier->last_name}") : null,
            'payment_breakdown_syp' => [
                'syp_new_amount' => (float) $log->paid_syp_new,
                // The rate stored on the row, never today's: a reprint must reproduce
                // the original receipt exactly.
                'exchange_rate_used' => (float) $log->rate_used,
            ],
            'paid_amount_usd' => (float) $log->paid_usd,
            // This voucher's own amount, unchanged. For a split tender it is one half of
            // what the student handed over — `tender` below is the whole of it.
            'total_amount_syp_new' => (float) $log->amount,
            // What actually crossed the counter. A payment settling a fine and the
            // course fee writes a voucher per part, and a receipt printed from either
            // part alone told the student they had paid half of what they had paid.
            'tender' => [
                'voucher_ids' => $legs->map(fn (MainTreasuryLog $leg) => (int) $leg->id)->all(),
                'total_amount_syp_new' => round((float) $legs->sum(fn (MainTreasuryLog $leg) => (float) $leg->amount), 2),
                'paid_amount_usd' => round((float) $legs->sum(fn (MainTreasuryLog $leg) => (float) $leg->paid_usd), 2),
                'paid_amount_syp_new' => round((float) $legs->sum(fn (MainTreasuryLog $leg) => (float) $leg->paid_syp_new), 2),
                'lines' => $legs->map(fn (MainTreasuryLog $leg) => [
                    'voucher_id' => (int) $leg->id,
                    'category' => $leg->category,
                    'description' => $leg->description,
                    'amount_syp_new' => (float) $leg->amount,
                    'paid_usd' => (float) $leg->paid_usd,
                    'paid_syp_new' => (float) $leg->paid_syp_new,
                ])->all(),
            ],
            // Fines are no longer inside total_price, so they are added back explicitly;
            // a receipt that ignored them would understate what the student still owes.
            'remaining_balance_syp_new' => ((float) $enrolment->total_price - (float) $enrolment->paid)
                + (float) StudentFine::where('student_course_id', $enrolment->id)
                    ->whereColumn('paid_amount', '<', 'amount')
                    ->get()
                    ->sum(fn (StudentFine $fine) => $fine->outstanding),
            // Deliberately still this voucher's own amount and not the tender's: the
            // string is an existing part of the contract and whatever reads the code back
            // matches it against the voucher it names.
            'qr_code_data' => implode('|', [
                $log->id, $enrolment->student->student_code, (float) $log->amount,
            ]),
            // ===================================================================
            // STUBBED: no table backs this yet.
            // TO-DO: rewire once barryvdh/laravel-dompdf is installed and the receipt
            // PDF is actually rendered to storage.
            // ===================================================================
            'receipt_url' => "/receipts/{$log->id}.pdf",
        ];
    }

    /**
     * What the enrolment still owes, course fee and unsettled fines together.
     *
     * The same definition dues() enforces in SQL and statement() reports in its header:
     * since fines became first-class, student_course.total_price is the COURSE FEE ALONE.
     * A gate reading total_price - paid therefore waves in a student whose only debt is a
     * fine, and hands over a certificate with fines still outstanding.
     */
    private function outstandingForEnrolment(StudentCourse $enrolment): float
    {
        // StudentFine carries BelongsToBranch and SoftDeletes, so this is already the
        // accountant's branch and a withdrawn fine is not a receivable.
        $finesOutstanding = (float) StudentFine::where('student_course_id', $enrolment->id)
            ->whereColumn('paid_amount', '<', 'amount')
            ->get()
            ->sum(fn (StudentFine $fine) => $fine->outstanding);

        return ((float) $enrolment->total_price - (float) $enrolment->paid) + $finesOutstanding;
    }

    /**
     * {@inheritDoc}
     *
     * The published form of the helper above, taking a student rather than an enrolment.
     *
     * Phase 2's deliverable claim gate (spec §2.9) needs this number from outside this
     * service, and the whole point of §2.9 is that it must not compute it for itself: the
     * only other definition of student debt anyone reaches for is `total_price - paid`,
     * which drops fines entirely. So the arithmetic stays here, in the one class that
     * owns what a student owes, and the gate asks.
     *
     * Summed over EVERY live enrolment, not just the newest. dues(), statement() and the
     * certificate gate all speak about one enrolment because that is the row they are
     * editing; a gate is different. A student part-way through their second course while
     * still owing on their first would return 0 from the latest row alone and walk out
     * with the goods — the same shape of hole as Phase 1's `total_price - paid`, which
     * returned 0 for a student who owed only a fine.
     *
     * activeEnrolment() still runs first, so a student with no live enrolment at this
     * branch is refused rather than told they owe nothing: `students` carries no
     * branch_id, so that refusal is the only thing scoping a claim to your own students.
     * Withdrawn enrolments are excluded — settling up is a matter for the withdrawal, not
     * for the counter.
     */
    #[Override]
    public function outstandingFor(int $studentId): float
    {
        // Throws for a student who is not this branch's to serve. The return is discarded:
        // it is the refusal that matters, not the row.
        $this->activeEnrolment($studentId);

        return (float) StudentCourse::where('student_id', $studentId)
            ->whereNull('withdrawn_at')
            ->sum(DB::raw(self::REMAINING_SQL));
    }

    #[Override]
    public function recordAttendance(int $reservationId, int $branchId): array
    {
        $reservation = StudentSessionReservation::with('studentCourse')->findOrFail($reservationId);

        // student_session_reservations has no branch_id and no BelongsToBranch, so the id
        // alone is institute-wide: without this an accountant could mark a session held at
        // another branch. The enrolment is where the branch lives — and under an
        // authenticated accountant the eager load is itself branch-scoped, so a foreign
        // session arrives here with a NULL studentCourse. Both cases are refused here.
        $enrolment = $reservation->studentCourse;

        if ($enrolment === null || (int) $enrolment->branch_id !== $branchId) {
            throw ValidationException::withMessages([
                'reservation_id' => "Session #{$reservationId} does not belong to your branch.",
            ]);
        }

        $remaining = $this->outstandingForEnrolment($enrolment);

        // Blacklisting is checked FIRST and reported on its own. A blacklisted student who
        // also owes money must be turned away for the reason that actually stands,
        // otherwise the counter sends them off to pay a balance that will not readmit them.
        if (StudentBlacklist::where('student_id', $enrolment->student_id)->exists()) {
            return [
                'is_allowed' => false,
                'attendance_status' => 'blocked_blacklisted',
                'remaining_balance_syp_new' => $remaining,
                'reason' => 'This student is blacklisted.',
            ];
        }

        // Owing money mid-course is normal. Entry is refused only once the agreed due date
        // has passed with a balance still outstanding; a null due date never blocks.
        //
        // lt(today()) rather than isPast(): due_date casts to a DATE, i.e. midnight, so
        // isPast() is already true one minute into the due date itself and would refuse
        // entry on the very day the money is still owed by.
        if ($remaining > 0 && $enrolment->due_date !== null && $enrolment->due_date->lt(today())) {
            return [
                'is_allowed' => false,
                'attendance_status' => 'blocked_unpaid',
                'remaining_balance_syp_new' => $remaining,
                'reason' => 'Outstanding balance is past its due date.',
            ];
        }

        DB::transaction(function () use ($reservation, $enrolment) {
            $current = $reservation->attended instanceof AttendanceStatus
                ? $reservation->attended->value
                : $reservation->attended;

            $reservation->attended = AttendanceStatus::ATTENDED->value;
            $reservation->save();

            // total_attended_sessions is a running counter the student's progress bar
            // divides by the course session_count, so a card scanned twice at the door
            // must not count the same session twice.
            if ($current !== AttendanceStatus::ATTENDED->value) {
                $enrolment->increment('total_attended_sessions');
            }
        });

        return [
            'is_allowed' => true,
            'attendance_status' => AttendanceStatus::ATTENDED->value,
            'remaining_balance_syp_new' => $remaining,
            'reason' => null,
        ];
    }

    #[Override]
    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // StudentCertificateRequest uses BelongsToBranch, so this is already the
        // accountant's branch.
        $query = StudentCertificateRequest::with(['studentCourse.student.user', 'studentCourse.course'])
            ->latest('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->paginate($perPage);
    }

    #[Override]
    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest
    {
        // The same eager load certificates() uses: CertificateResource reads the student
        // and the course through the enrolment, and this row goes back through it too.
        $request = StudentCertificateRequest::with(['studentCourse.student.user', 'studentCourse.course'])
            ->findOrFail($id);

        if ($status === CertificateRequestStatus::RECEIVED->value) {
            $enrolment = $request->studentCourse;

            if ($enrolment === null) {
                throw ValidationException::withMessages([
                    'status' => "Certificate request #{$id} is not linked to an enrolment at your branch, "
                        .'so its balance cannot be checked.',
                ]);
            }

            // Fines included, via outstandingFor(): the certificate is the last piece of
            // leverage the branch holds, and total_price - paid alone would hand it over
            // to a student whose fee is settled but whose fines are not.
            if ($this->outstandingForEnrolment($enrolment) > 0) {
                throw ValidationException::withMessages([
                    'status' => 'A certificate cannot be handed over while a balance is outstanding.',
                ]);
            }

            $request->delivered_at = now();
        }

        // paid_at exists for the reason the migration gives for both stamps: status says
        // where the request is, these say when it got there, and updated_at alone loses
        // the payment date at the next state change. Stamped once only, so re-confirming
        // a payment cannot move the date the money was taken.
        //
        // TO-DO: this stamp is the ONLY record that a certificate was paid for. No
        // main_treasury_logs row is written here and no fee is charged anywhere else in
        // this API, so `status = paid` plus paid_at assert that money moved with nothing
        // behind them: the drawer never sees the cash, the daily figures never count it,
        // and the student's statement never shows it. Known and accepted for now — the
        // certificate fee has no price column to charge and no owner decision on where it
        // should land. Route the payment through TreasuryService::record() when it does.
        if ($status === CertificateRequestStatus::PAID->value && $request->paid_at === null) {
            $request->paid_at = now();
        }

        $request->status = $status;
        $request->save();

        return $request;
    }

    #[Override]
    public function withdraw(int $studentId, array $data): StudentCourse
    {
        return DB::transaction(function () use ($studentId, $data) {
            // The enrolment is the only lock taken here, so this sits at the head of the
            // canonical enrolment → fines → treasury order and can deadlock with nothing.
            // It matters because recordPayment() selects the same row through the same
            // whereNull('withdrawn_at'): the lock is what makes a payment and a withdrawal
            // arriving together serialise rather than interleave, so the cash either lands
            // on a live enrolment or is refused against a closed one.
            $enrolment = $this->activeEnrolment($studentId, lock: true);

            // No refund, by policy. The enrolment is closed and the balance frozen exactly
            // as it stands — nothing is written to the treasury and no fine is waived — so
            // the statement still shows what was owed at the moment of withdrawal.
            $enrolment->withdrawn_at = now();
            $enrolment->withdrawal_reason = $data['withdrawal_reason'];
            $enrolment->ended = true;
            $enrolment->save();

            $this->audit->record(
                AuditAction::WITHDRAW_STUDENT->value,
                'Students',
                (string) $studentId,
                [
                    'enrolment_id' => $enrolment->id,
                    'withdrawal_reason' => $data['withdrawal_reason'],
                    // Frozen off the row already in hand — no extra query. An argument
                    // is evaluated BEFORE record() is entered, so anything that could
                    // throw here would throw OUTSIDE the logger's guard and take the
                    // withdrawal down with it. Only loaded attributes go in metadata.
                    'total_price' => (float) $enrolment->total_price,
                    'paid' => (float) $enrolment->paid,
                ],
            );

            return $enrolment;
        });
    }

    // ---- Phase 4 (endpoints 6-8): the dues header, the fines list, the fine payment ----

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function summary(int $branchId): array
    {
        // Every figure below is an aggregate of the SAME expressions dues() filters and
        // labels each row with. That is the point of writing them here rather than
        // re-deriving: a header that totals `total_price - paid` would drop every
        // unsettled fine and disagree with the list printed underneath it — the Phase 1
        // bug that let a student owing only a fine through the arrears gate.
        $totals = $this->branchEnrolments($branchId)
            ->selectRaw('count(*) as enrolments')
            ->selectRaw('count(distinct student_course.student_id) as students')
            ->selectRaw('coalesce(sum('.self::TOTAL_CHARGED_SQL.'), 0) as charged')
            ->selectRaw('coalesce(sum('.self::PAID_TOTAL_SQL.'), 0) as collected')
            ->selectRaw('coalesce(sum('.self::REMAINING_SQL.'), 0) as outstanding')
            // SUM(CASE WHEN ...) rather than three COUNT queries: standard SQL that MySQL
            // and SQLite compile identically, and one pass over the same rows, so the
            // three counts cannot be taken from three different instants.
            ->selectRaw('coalesce(sum(case when '.self::REMAINING_SQL.' <= 0 then 1 else 0 end), 0) as paid_count')
            ->selectRaw('coalesce(sum(case when '.self::PAID_TOTAL_SQL.' > 0 and '
                .self::REMAINING_SQL.' > 0 then 1 else 0 end), 0) as partial_count')
            ->selectRaw('coalesce(sum(case when '.self::PAID_TOTAL_SQL.' <= 0 and '
                .self::REMAINING_SQL.' > 0 then 1 else 0 end), 0) as unpaid_count')
            ->first();

        return [
            'total_students' => (int) $totals->students,
            'total_enrolments' => (int) $totals->enrolments,
            // Fee AND fines, so total - collected == outstanding holds on the wire, the
            // same guarantee StudentDuesResource makes per row.
            'total_charged_syp_new' => round((float) $totals->charged, 2),
            'total_collected_syp_new' => round((float) $totals->collected, 2),
            'total_outstanding_syp_new' => round((float) $totals->outstanding, 2),
            // The three arms of dues()'s status filter, in the same precedence: 'paid'
            // wins over 'unpaid' for a zero-fee enrolment. They partition the enrolments
            // exactly, so the three always sum to total_enrolments.
            'paid_count' => (int) $totals->paid_count,
            'partially_paid_count' => (int) $totals->partial_count,
            'unpaid_count' => (int) $totals->unpaid_count,
            'overdue_count' => $this->overdueCount($branchId),
        ];
    }

    /**
     * The live enrolments of one branch, as the reports service scopes them.
     *
     * withoutGlobalScope('branch') plus an explicit predicate, never withoutGlobalScopes():
     * the latter also strips SoftDeletes. The scope only exists while a user is
     * authenticated, so leaning on it would sum every branch in the institute for a
     * caller that resolved this service from a console command or a test.
     */
    private function branchEnrolments(int $branchId): Builder
    {
        return StudentCourse::withoutGlobalScope('branch')
            ->where('student_course.branch_id', $branchId)
            ->whereNull('withdrawn_at');
    }

    /**
     * Enrolments past their due date that still owe something.
     *
     * whereDate, not a string comparison: due_date is a DATE column the model casts to
     * `date`, and Laravel writes a Carbon back as 'Y-m-d H:i:s' — MySQL truncates that in
     * a DATE column and SQLite stores it whole, so a plain `<` disagrees between the two
     * drivers on the boundary day. whereDate compiles to a day-granular comparison on
     * both (FinancialReportService §3).
     */
    private function overdueCount(int $branchId): int
    {
        return $this->branchEnrolments($branchId)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', now()->toDateString())
            ->whereRaw(self::REMAINING_SQL.' > 0')
            ->count();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function fines(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        $query = StudentFine::withoutGlobalScope('branch')
            ->with(['studentCourse.student.user', 'studentCourse.course', 'issuedBy'])
            ->where('student_fines.branch_id', $branchId)
            // By id, not created_at: two fines levied in the same second would otherwise
            // come back in engine order and page 2 could repeat a row from page 1.
            ->latest('id');

        // Filtered in SQL, BEFORE paginate(), so total_items counts the rows the caller
        // actually gets — the mistake dues() documents at length. `status` is not a
        // column: it is the comparison between two, and these two arms mirror
        // StudentFineResource's derivation term for term. If they drift, the list says
        // one thing and each row's label says another.
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            match ($filters['status']) {
                'paid' => $query->whereColumn('paid_amount', '>=', 'amount'),
                'unpaid' => $query->whereColumn('paid_amount', '<', 'amount'),
                // Anything else filters nothing, matching how transactions() treats
                // type=all.
                default => $query,
            };
        }

        if (! empty($filters['search'])) {
            // Escaped, then wrapped: a student typed with a % or an _ is a name, not a
            // wildcard, and LIKE would otherwise widen the page silently.
            $term = '%'.addcslashes((string) $filters['search'], '%_\\').'%';

            // Grouped, not chained: an ungrouped orWhere would escape the branch
            // predicate above and put another branch's fines on the page.
            $query->where(fn ($q) => $q
                ->where('reason', 'like', $term)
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
    public function payFine(int $fineId, array $data, int $branchId, int $employeeId): StudentFine
    {
        // The cancelled currency, first and outside the transaction: nothing has been
        // written yet, so a refusal here costs no rollback (spec §2.2).
        $this->refuseCancelledCurrency($data);

        $rate = $this->exchangeRateService->currentRate();
        $usd = (float) ($data['amountUSD'] ?? 0);
        $sypNew = (float) ($data['amountSypNew'] ?? 0);
        $amount = round(($usd * $rate) + $sypNew, 2);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A payment must be greater than zero.']);
        }

        // The same $100 rule recordPayment() applies, read from the branch rather than
        // assumed: a note that has to be traceable is no less traceable because the cash
        // was for a fine.
        $branch = Branch::withoutGlobalScope('branch')->findOrFail($branchId);
        $banknotes = $data['banknotes'] ?? [];
        $hundreds = collect($banknotes)->where('denomination', 100)->count();

        if ($branch->require_100_dollar_serial && $usd >= 100 && $hundreds === 0) {
            throw ValidationException::withMessages([
                'banknotes' => 'A serial number is required for every $100 note at this branch.',
            ]);
        }

        // Written from the call site because a DB::transaction guard is inert under test
        // — RefreshDatabase already holds one, so a missing wrapper still passes.
        return DB::transaction(function () use ($fineId, $data, $branchId, $employeeId, $usd, $sypNew, $amount, $banknotes) {
            // Read UNLOCKED, and only to learn which enrolment this fine hangs off. The
            // lock order is enrolment → fines → treasury, so the enrolment has to be
            // taken first, and it cannot be named without reading the fine — reading is
            // not locking, and the authoritative re-read under the lock is three lines
            // down. Phase 1 shipped two deadlocks by inverting this order, one of them
            // confirmed with a live `ERROR 1205 lock wait timeout`.
            $unlocked = StudentFine::withoutGlobalScope('branch')->findOrFail($fineId);

            // Fenced to the caller's own branch (spec §4.1), before anything is written.
            // Taking cash for another branch's fine credits a receivable nobody there
            // agreed to settle and puts the money in the wrong drawer.
            if ((int) $unlocked->branch_id !== $branchId) {
                throw AccountantApiException::forbidden(
                    'Unauthorized. You may only collect fines levied at your own branch.'
                );
            }

            // ---- CANONICAL LOCK ORDER: enrolment -> fines -> treasury ----------------
            $enrolment = StudentCourse::withoutGlobalScope('branch')
                ->whereKey($unlocked->student_course_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Re-read under the lock. paid_amount is a running total read here and
            // written below, so two cashiers taking cash against the same fine would
            // otherwise both see it unsettled and both allocate against it.
            $fine = StudentFine::withoutGlobalScope('branch')
                ->whereKey($fineId)
                ->lockForUpdate()
                ->firstOrFail();

            $outstanding = round((float) $fine->amount - (float) $fine->paid_amount, 2);

            if ($outstanding <= 0) {
                throw AccountantApiException::conflict('This fine has already been settled.');
            }

            if ($amount > $outstanding) {
                // Not spilled onto the next fine the way recordPayment() does. This
                // endpoint names ONE fine, so cash the named fine cannot absorb has
                // nowhere to go that the caller asked for — silently moving it would
                // settle a fine nobody at the counter mentioned.
                throw ValidationException::withMessages([
                    'amount' => "This payment exceeds the fine's outstanding balance of {$outstanding}.",
                ]);
            }

            // Through record(), never into main_treasury_logs (spec §2.3): it holds the
            // exchange-rate guard, the negative-amount guard, the drawer lock and the
            // serials. It takes the treasury lock LAST, which is what the ordering above
            // exists to guarantee.
            $log = $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::INCOME->value,
                'category' => TreasuryCategory::FINES->value,
                'title' => 'Fine payment',
                'description' => $data['description'] ?? "Payment against fine #{$fine->id}",
                'paid_usd' => $usd,
                'paid_syp_new' => $sypNew,
                // The FINE, not the enrolment: this voucher settles one named receivable,
                // and statement() reads student_course rows through their own logs.
                'source_type' => 'student_fines',
                'source_id' => $fine->id,
                'student_id' => $enrolment->student_id,
                'banknotes' => $banknotes,
            ]);

            $booked = round((float) $log->amount, 2);

            // The authoritative gate. $amount came from a currentRate() read taken before
            // the transaction; record() makes its own read, so a rate change landing
            // between the two can book more than the gate approved. The throw rolls the
            // voucher, the drawer balance and the serials back with it.
            if ($booked > $outstanding) {
                throw ValidationException::withMessages([
                    'amount' => "This payment exceeds the fine's outstanding balance of {$outstanding}.",
                ]);
            }

            $fine->paid_amount = round((float) $fine->paid_amount + $booked, 2);

            // Stamped only on SETTLEMENT, never on a partial. paid_at is what the fines
            // list reports as the payment date next to a derived status, and a row
            // reading `unpaid` beside a payment date is a contradiction somebody would
            // have to resolve by opening the ledger.
            if (round((float) $fine->paid_amount, 2) >= round((float) $fine->amount, 2)) {
                $fine->paid_at = now();
            }

            $fine->save();

            // The same commission the split path pays. A fine collected at the counter is
            // the same event whichever endpoint took it, and paying commission on one
            // route but not the other would make an employee's earnings depend on which
            // screen the cashier used.
            $this->payFineCommission($employeeId, $booked, $log, $enrolment);

            // Keyed on the FINE, not the student: this operation names one receivable and
            // "what happened to fine 42?" is the question the trail has to answer. The
            // student is in the metadata, and the treasury's own record_transaction line
            // carries the voucher as its entity.
            $this->audit->record(
                AuditAction::PAY_FINE->value,
                'StudentFines',
                (string) $fine->id,
                [
                    'branch_id' => $branchId,
                    'student_id' => $enrolment->student_id,
                    'enrolment_id' => $enrolment->id,
                    'amount_syp_new' => $booked,
                    'paid_usd' => $usd,
                    'paid_syp_new' => $sypNew,
                    'treasury_log_id' => $log->id,
                    'settled' => $fine->paid_at !== null,
                ],
            );

            // Set as a relation rather than written to a column: `treasury_log_id` on this
            // row is the ZERO-CASH LEVY voucher adjust() wrote, and overwriting it would
            // erase the record of who imposed the fine and when. The payment voucher is
            // handed to the Resource this way, which costs no query and persists nothing.
            return $fine->setRelation('paymentLog', $log);
        });
    }
}
