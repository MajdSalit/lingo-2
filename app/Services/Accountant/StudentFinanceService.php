<?php

namespace App\Services\Accountant;

use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\Branch;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Override;

class StudentFinanceService implements StudentFinanceServiceInterface
{
    public function __construct(
        private readonly TreasuryServiceInterface $treasuryService,
        private readonly ExchangeRateServiceInterface $exchangeRateService,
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

    #[Override]
    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $query = StudentCourse::with(['student.user', 'course.language', 'course.level'])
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
            $query->where(function ($q) use ($filters) {
                match ($filters['status']) {
                    'paid' => $q->whereColumn('paid', '>=', 'total_price'),
                    'partial' => $q->where('paid', '>', 0)->whereColumn('paid', '<', 'total_price'),
                    // The second clause mirrors the precedence in the match() below, where
                    // 'paid' wins over 'unpaid'. A zero-fee enrolment has paid = 0 AND
                    // remaining = 0; without it that row would be listed under
                    // ?status=unpaid while the response body labelled it 'paid'.
                    'unpaid' => $q->where('paid', '<=', 0)->whereColumn('paid', '<', 'total_price'),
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
            $remaining = (float) $row->total_price - (float) $row->paid;
            $row->setAttribute('remaining_amount', $remaining);
            $row->setAttribute('payment_status', match (true) {
                $remaining <= 0 => 'paid',
                (float) $row->paid > 0 => 'partial',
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
        $hundreds = collect($data['banknotes'] ?? [])->where('denomination', 100)->count();

        if ($branch->require_100_dollar_serial && $usd >= 100 && $hundreds === 0) {
            throw ValidationException::withMessages([
                'banknotes' => 'A serial number is required for every $100 note at this branch.',
            ]);
        }

        return DB::transaction(function () use ($branchId, $employeeId, $data, $usd, $sypNew, $amount, $studentId) {
            // Read the balance inside the transaction, under the lock, so the value the
            // overpayment check trusts is the value the credit below writes back.
            $enrolment = $this->activeEnrolment($studentId, lock: true);
            $remaining = (float) $enrolment->total_price - (float) $enrolment->paid;

            if ($amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => "This payment exceeds the outstanding balance of {$remaining}.",
                ]);
            }

            $log = $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::INCOME->value,
                'category' => TreasuryCategory::COURSE_FEES->value,
                'title' => 'Student payment',
                'description' => $data['description'] ?? "Payment for enrolment #{$enrolment->id}",
                'paid_usd' => $usd,
                'paid_syp_new' => $sypNew,
                'source_type' => 'student_course',
                'source_id' => $enrolment->id,
                'student_id' => $studentId,
                'banknotes' => $data['banknotes'] ?? [],
            ]);

            // The authoritative overpayment gate. The check above ran on $amount, which
            // came from a currentRate() read taken before the transaction; record() makes
            // its own read, so a rate change landing between the two can book more than
            // the gate approved. Re-check the figure that was actually booked — the
            // throw rolls back the log, the drawer balance and the serials with it.
            if ((float) $log->amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => "This payment exceeds the outstanding balance of {$remaining}.",
                ]);
            }

            // The running total moves in the same transaction as the log, so the drawer
            // and the student ledger cannot disagree. It moves by the amount the log
            // actually booked, never by a separately recomputed figure.
            $enrolment->paid = (float) $enrolment->paid + (float) $log->amount;

            if (! empty($data['new_due_date'])) {
                $enrolment->due_date = $data['new_due_date'];
            }

            $enrolment->save();

            return $log;
        });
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
            // A fine raises what the student owes; it is not cash in the drawer, so it is
            // recorded as a receivable against the enrolment, not as treasury income.
            $enrolment->total_price = (float) $enrolment->total_price + $amount;
            $enrolment->save();

            return $this->treasuryService->record($branchId, $employeeId, [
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
        });
    }

    #[Override]
    public function statement(int $studentId): array
    {
        $enrolment = $this->activeEnrolment($studentId);
        $enrolment->load(['student.user', 'course']);
        $user = $enrolment->student->user;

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

        foreach ($logs as $log) {
            $paid = (float) $log->amount;

            if ($paid <= 0) {
                continue;   // a fine row: the charge is already in total_price above
            }

            $balance += $paid;

            $rows[] = [
                'id' => $log->id,
                'date' => $log->created_at?->toDateString(),
                'type' => $log->reversal_of_id ? 'reversal' : 'payment',
                'description' => $log->description,
                'amount_syp_new' => $paid,
                'balance_syp_new' => $balance,
                'receipt_number' => $log->id,
            ];
        }

        return [
            'student_id' => $enrolment->student_id,
            'student_code' => $enrolment->student->student_code,
            'student_name' => trim("{$user->first_name} {$user->last_name}"),
            'total_fee_syp_new' => (float) $enrolment->total_price,
            'total_paid_syp_new' => (float) $enrolment->paid,
            'remaining_balance_syp_new' => (float) $enrolment->total_price - (float) $enrolment->paid,
            'transactions' => $rows,
        ];
    }

    #[Override]
    public function receipt(int $treasuryLogId): array
    {
        $log = MainTreasuryLog::with(['executedBy.user', 'branch'])->findOrFail($treasuryLogId);

        $enrolment = StudentCourse::with(['student.user', 'course'])->findOrFail($log->source_id);
        $student = $enrolment->student->user;
        $cashier = $log->executedBy?->user;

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
            'total_amount_syp_new' => (float) $log->amount,
            'remaining_balance_syp_new' => (float) $enrolment->total_price - (float) $enrolment->paid,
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

    #[Override]
    public function recordAttendance(int $reservationId, int $branchId): array
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }

    #[Override]
    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }

    #[Override]
    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }

    #[Override]
    public function withdraw(int $studentId, array $data): StudentCourse
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }
}
