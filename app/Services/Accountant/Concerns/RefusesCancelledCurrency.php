<?php

namespace App\Services\Accountant\Concerns;

use Illuminate\Validation\ValidationException;

/**
 * The cancelled currency's refusal (spec §2.2), written once.
 *
 * Phase 1 dropped the old Syrian pound entirely — the government cancelled it and three
 * phases of schema assume two legs — but the v4 bodies still carry `sypOld` /
 * `sypOldAmount`. Those keys are DECLARED by every write FormRequest so they survive
 * validated() and reach a service, which refuses a non-zero value rather than discarding
 * it. Answering 201 and dropping the leg would leave a cashier's drawer short by whatever
 * they were handed, with the receipt agreeing that nothing was taken — the worst failure
 * available on this surface.
 *
 * It lives in a trait because four v4 endpoints move cash — dispense, fine payment,
 * receipt collection and salary payment — and a safety rule copied into four services is
 * a rule that will be right in three of them. Both spellings are checked, because a leg
 * refused under one name and ignored under the other is the same silent loss.
 */
trait RefusesCancelledCurrency
{
    protected function refuseCancelledCurrency(array $data): void
    {
        foreach (['sypOld', 'sypOldAmount'] as $key) {
            if ((float) ($data[$key] ?? 0) != 0.0) {
                throw ValidationException::withMessages([
                    $key => 'The old Syrian pound was cancelled and cannot be recorded. '
                        .'Take the payment in USD or in the new pound, or record it as zero.',
                ]);
            }
        }
    }
}
