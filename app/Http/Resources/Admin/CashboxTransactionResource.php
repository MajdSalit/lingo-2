<?php

namespace App\Http\Resources\Admin;

use App\Enums\TreasuryLogType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One treasury log row in the contract's four-column split (spec §5.2).
 *
 * Exactly one of receiptsSYP / receiptsUSD / paymentsSYP / paymentsUSD is non-null on
 * any given row — the direction picks the pair, the presence of a USD leg picks the
 * column within it. The other three are null, which is what the contract example shows.
 *
 * Serves rows from BOTH `admin_treasury_logs` and `main_treasury_logs`. The admin table
 * has neither `paid_usd` nor `is_paid`, so `$this->paid_usd` and `$this->is_paid`
 * resolve to null there and the row lands in the SYP column with `isPaid: null`. That
 * matches the contract, where isPaid is true on one row and null on the rest. DO NOT add
 * those columns to admin_treasury_logs to "fix" it.
 */
class CashboxTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // transaction_type is cast to the TreasuryLogType enum on both models, so a bare
        // `=== 'income'` comparison against the backing string is always false. Normalise
        // first — getting this wrong files every receipt as a payment.
        $type = $this->transaction_type instanceof TreasuryLogType
            ? $this->transaction_type->value
            : $this->transaction_type;

        $isReceipt = $type === TreasuryLogType::INCOME->value;
        $usd = (float) ($this->paid_usd ?? 0);

        return [
            'transactionId' => 'trx-'.$this->id,
            'date' => $this->created_at?->toDateString(),
            'receiptsSYP' => $isReceipt && $usd <= 0 ? (float) $this->amount : null,
            'receiptsUSD' => $isReceipt && $usd > 0 ? $usd : null,
            'paymentsSYP' => ! $isReceipt && $usd <= 0 ? (float) $this->amount : null,
            'paymentsUSD' => ! $isReceipt && $usd > 0 ? $usd : null,
            'description' => $this->description,
            'isPaid' => $this->is_paid ?? null,
        ];
    }
}
