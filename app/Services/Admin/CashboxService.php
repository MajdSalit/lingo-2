<?php

namespace App\Services\Admin;

use App\Enums\TreasuryLogType;
use App\Interfaces\Admin\CashboxServiceInterface;
use App\Models\AdminTreasury;
use App\Models\AdminTreasuryLog;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * Admin cashbox — spec §5.2.
 *
 * DELIBERATELY UNDECORATED AND UNCACHED. Every other Admin read in this phase can be
 * served a second late; a balance cannot. A stale cashbox figure is a money bug, not a
 * slow page, so there is no Cached decorator for this service and there should not be.
 *
 * Every query names its branch explicitly and drops the `branch` global scope rather
 * than leaning on `BelongsToBranch`. The scope reads the AUTHENTICATED user's branch,
 * and the controller has already resolved the branch it means; a figure that is about
 * to be compared against cash in a drawer must come from the branch that was named.
 */
class CashboxService implements CashboxServiceInterface
{
    #[Override]
    public function index(int $branchId, int $employeeId, int $perPage = 10): array
    {
        $treasury = AdminTreasury::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->first();

        return [
            'summary' => $this->summary(
                (float) ($treasury?->balance ?? 0),
                $branchId,
                AdminTreasuryLog::withoutGlobalScope('branch')->where('branch_id', $branchId),
            ),
            'paginator' => $this->paginate(
                AdminTreasuryLog::withoutGlobalScope('branch')->where('branch_id', $branchId),
                $perPage,
            ),
        ];
    }

    #[Override]
    public function accountantCashbox(int $branchId, int $perPage = 10): array
    {
        $treasury = MainTreasury::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->first();

        return [
            'summary' => $this->summary(
                (float) ($treasury?->balance ?? 0),
                $branchId,
                MainTreasuryLog::withoutGlobalScope('branch')->where('branch_id', $branchId),
            ),
            'paginator' => $this->paginate(
                MainTreasuryLog::withoutGlobalScope('branch')->where('branch_id', $branchId),
                $perPage,
            ),
        ];
    }

    /**
     * One movement in or out of the admin's own cashbox.
     *
     * `Receipt` credits, `Payment` debits, and the log row and the balance move inside
     * one transaction so a half-written movement cannot survive. The treasury row is
     * locked first: two concurrent writes that both read the old balance would otherwise
     * lose one of them (lockForUpdate is a no-op on SQLite and load-bearing on MySQL).
     *
     * CURRENCY CAVEAT. The contract lets `currency` be USD, but `admin_treasury_logs`
     * has no `paid_usd` column and none is being added (spec §5.2 is explicit). A USD
     * transaction is therefore stored as its nominal `amount` against a SYP balance. The
     * USD side of the cashbox is real only on `main_treasury_logs`.
     */
    #[Override]
    public function storeTransaction(int $branchId, int $employeeId, array $data): AdminTreasuryLog
    {
        return DB::transaction(function () use ($branchId, $employeeId, $data) {
            $treasury = AdminTreasury::withoutGlobalScope('branch')
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $isReceipt = $data['transactionType'] === 'Receipt';
            $amount = (float) $data['amount'];

            // The FormRequest already enforces min:0.01, but the service is the layer
            // that owns the invariant: a negative leg would forge a debit out of a
            // credit for any caller that reaches this method directly.
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'A cashbox transaction cannot carry a zero or negative amount.',
                ]);
            }

            $log = AdminTreasuryLog::create([
                'branch_id' => $branchId,
                'admin_treasury_id' => $treasury->id,
                'employee_id' => $employeeId,
                'transaction_type' => $isReceipt
                    ? TreasuryLogType::INCOME->value
                    : TreasuryLogType::EXPENSE->value,
                'amount' => $amount,
                'description' => $data['description'],
            ]);

            $treasury->balance = (float) $treasury->balance + ($isReceipt ? $amount : -$amount);
            $treasury->save();

            return $log;
        });
    }

    /**
     * The accountant handing the day's cash up to the admin (spec §1 decision 11).
     *
     * ⚠️ INFERRED, NOT CONTRACTED. The Postman entry for POST /api/cashbox/handover has
     * no request body and no response example at all. The direction, the body below and
     * the response shape were all read off the adjacency of GET /finance/accountant-cashbox
     * in the same folder. Spec §8 item 2 records this. Expect it to be reshaped.
     *
     * Debits the branch's main treasury (the accountant's) and credits the admin's, with
     * one log row on each side, inside one transaction. A handover larger than the main
     * treasury holds is refused: a negative treasury is not a state this system has a
     * meaning for.
     */
    #[Override]
    public function handover(int $branchId, int $employeeId, array $data): array
    {
        return DB::transaction(function () use ($branchId, $employeeId, $data) {
            // lockForUpdate is a no-op on SQLite (CI) and load-bearing on MySQL. Both
            // treasuries are locked in a fixed order — main first, then admin — so two
            // concurrent handovers cannot deadlock against each other.
            $main = MainTreasury::withoutGlobalScope('branch')
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $admin = AdminTreasury::withoutGlobalScope('branch')
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $amount = (float) $data['amount'];

            if ($amount > (float) $main->balance) {
                throw ValidationException::withMessages([
                    'amount' => 'The accountant cashbox holds only '.$main->balance.' SYP.',
                ]);
            }

            $description = $data['description'] ?? 'Cash handover to the admin treasury';

            MainTreasuryLog::create([
                'branch_id' => $branchId,
                'treasury_id' => $main->id,
                'employee_id' => $employeeId,
                'transaction_type' => TreasuryLogType::EXPENSE->value,
                'amount' => $amount,
                'description' => $description,
            ]);

            AdminTreasuryLog::create([
                'branch_id' => $branchId,
                'admin_treasury_id' => $admin->id,
                'employee_id' => $employeeId,
                'transaction_type' => TreasuryLogType::INCOME->value,
                'amount' => $amount,
                'description' => $description,
            ]);

            // Written through the locked models rather than decrement()/increment():
            // those issue their own UPDATE and would step outside the row we just read.
            $main->balance = (float) $main->balance - $amount;
            $main->save();

            $admin->balance = (float) $admin->balance + $amount;
            $admin->save();

            return [
                'amount' => $amount,
                'currency' => 'SYP',
                'accountantBalanceSYP' => (float) $main->balance,
                'adminBalanceSYP' => (float) $admin->balance,
                'handedOverAt' => now()->toDateTimeString(),
            ];
        });
    }

    /**
     * The summary card both list endpoints answer with.
     *
     * `usdBalance` always comes from `main_treasury_logs`, on BOTH endpoints: that is the
     * only table in the system carrying a `paid_usd` column, so it is the only place a
     * USD holding can be read from (spec §1 decision 9). `admin_treasury_logs` has no USD
     * side at all, and none is being added.
     *
     * @param  Builder<AdminTreasuryLog|MainTreasuryLog>  $logs  the log query this endpoint counts today's rows from
     * @return array<string, mixed>
     */
    private function summary(float $balance, int $branchId, Builder $logs): array
    {
        return [
            'currentBalanceSYP' => $balance,
            'usdBalance' => $this->usdBalance($branchId),
            'todayTransactionsCount' => (clone $logs)->whereDate('created_at', today())->count(),
        ];
    }

    /** Income less expense on the USD legs of the branch's accountant vouchers. */
    private function usdBalance(int $branchId): float
    {
        $logs = MainTreasuryLog::withoutGlobalScope('branch')->where('branch_id', $branchId);

        return round(
            (float) (clone $logs)->where('transaction_type', TreasuryLogType::INCOME->value)->sum('paid_usd')
            - (float) (clone $logs)->where('transaction_type', TreasuryLogType::EXPENSE->value)->sum('paid_usd'),
            2
        );
    }

    /**
     * Newest first by id, not by created_at: two rows written by one handover share a
     * timestamp to the second, and only the id orders them deterministically.
     *
     * @param  Builder<AdminTreasuryLog|MainTreasuryLog>  $logs
     */
    private function paginate(Builder $logs, int $perPage): LengthAwarePaginator
    {
        return $logs->latest('id')->paginate($perPage);
    }
}
