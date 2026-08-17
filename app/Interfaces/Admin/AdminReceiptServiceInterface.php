<?php

namespace App\Interfaces\Admin;

use App\Models\RegistrationReceipt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The Admin side of `registration_receipts` (spec §5.5).
 *
 * The Accountant already COLLECTS on these rows
 * (`POST /accountant/registration/receipts/{id}/collect`). This interface is the missing
 * SEND side: raising the receipt the counter later collects against.
 *
 * `index()` returns a plain Collection, not a paginator — the contract example for
 * `getRegistrationReceipts` carries no `pagination` block (spec §8 item 7).
 */
interface AdminReceiptServiceInterface
{
    /** Every receipt raised at this branch, newest first. */
    public function index(int $branchId): Collection;

    /**
     * Raise a pending receipt against the enrolment named in $data.
     *
     * @throws ValidationException when the student/course names do
     *                             not resolve to exactly one live enrolment at this branch.
     */
    public function send(int $branchId, array $data): RegistrationReceipt;
}
