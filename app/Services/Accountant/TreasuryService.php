<?php

namespace App\Services\Accountant;

use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\TreasuryClosure;
use App\Models\UsdBanknoteSerial;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Override;

class TreasuryService implements TreasuryServiceInterface
{
    public function __construct(
        private readonly ExchangeRateServiceInterface $exchangeRateService,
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

            $treasury = MainTreasury::withoutGlobalScope('branch')
                ->lockForUpdate()
                ->findOrFail($original->treasury_id);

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
                'description' => $reason,
                'source_type' => $original->source_type,
                'source_id' => $original->source_id,
                'reversal_of_id' => $original->id,
            ]);

            $treasury->balance += $flipped === TreasuryLogType::INCOME->value
                ? $original->amount
                : -$original->amount;
            $treasury->save();

            return $reversal;
        });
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

        return TreasuryClosure::create([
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
