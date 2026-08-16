<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Taking cash against one named fine — `POST /financials/fines/{id}/pay`.
 *
 * The cancelled currency's legs are DECLARED here so they survive validated() and reach
 * the service, which refuses a non-zero value with a 422 (spec §2.2). Leaving them
 * undeclared would strip them silently, and a cashier's "I took 50,000 old pounds" would
 * vanish between the form and the drawer — which is the failure the rule exists to
 * prevent, wearing a passing test's clothes.
 *
 * The fine and the branch both come from outside the body: the fine from the URL, the
 * branch from the authenticated employee. Neither is accepted here, so a body cannot
 * redirect a payment onto another branch's receivable.
 *
 * Body keys are camelCase, matching the phase's contract idiom; responses stay snake_case.
 */
class PayStudentFineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // At least one leg, and min:0 here and again inside TreasuryService::record(),
            // which is the one place a voucher's legs are really guarded.
            'amountUSD' => ['required_without:amountSypNew', 'numeric', 'min:0'],
            'amountSypNew' => ['required_without:amountUSD', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:1000'],
            // Feeds usd_banknote_serials. The branch's require_100_dollar_serial rule is
            // applied by the service, which is also called directly.
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
            // Accepted, then refused by the service unless zero. Both spellings the v4
            // bodies use, because a leg refused under one name and ignored under the
            // other is the same silent loss.
            'sypOld' => ['nullable', 'numeric'],
            'sypOldAmount' => ['nullable', 'numeric'],
        ];
    }
}
