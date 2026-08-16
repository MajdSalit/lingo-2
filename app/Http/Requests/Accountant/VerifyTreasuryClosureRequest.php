<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The pre-closure count — `POST /treasury/closures/verify`.
 *
 * A POST that writes nothing: the cashier states what they counted and the service
 * answers with what the system says should be there. The branch is not accepted here —
 * it comes from the authenticated employee — so a body cannot ask for another branch's
 * drawer figure.
 *
 * No `sypOld` legs are declared, unlike every other v4 write body: nothing is recorded,
 * so there is no leg to lose. A count of cancelled notes is not money this API can be
 * asked to hold on to.
 *
 * Body keys are camelCase, matching the phase's contract idiom; responses stay snake_case.
 */
class VerifyTreasuryClosureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // An empty drawer is a legitimate count, so zero is allowed; a negative one
            // is not a count of anything.
            'countedUSD' => ['required', 'numeric', 'min:0'],
        ];
    }
}
