<?php

namespace App\Services\Admin;

use App\Enums\AuditAction;
use App\Interfaces\Admin\EmployeeServiceInterface;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditLogger;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Override;

class EmployeeService implements EmployeeServiceInterface
{
    /**
     * The `create_user` line of the Accountant audit trail (Phase 3, spec §2.3) is
     * written from HERE, because this is where a staff user is actually created: the
     * Accountant's POST /accountant/users deliberately reuses this service rather than
     * growing a parallel one, and the spec's "UserService" does not exist. Writing the
     * line at the controller instead would leave the Admin route creating users with no
     * trail at all.
     *
     * Defaulted for the same reason as the Accountant services: EmployeeServiceTest
     * builds this class with `new EmployeeService`, and the container still resolves the
     * type through make() when the binding builds it.
     */
    public function __construct(
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    #[Override]
    public function createEmployee(array $data): bool
    {
        // 1-getting the admin who's creating the employees to get his branch id
        /** @var User $admin */
        $admin = Auth::user();
        $adminBranchId = $admin->employee?->branch_id;

        if (! $adminBranchId) {
            throw new Exception('Unauthorized: Admin is not assigned to a valid branch.');
        }

        DB::transaction(function () use ($data, $adminBranchId) {
            // creating the core user
            // NOTE: no Hash::make here — User::$casts declares 'password' => 'hashed',
            // so hashing again would double-hash and break login.
            $user = User::create([
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone_number' => $data['phone_number'],
                'password' => $data['password'],
            ]);

            // the role lives on the role_user pivot, not on a users column
            $user->roles()->attach($data['role_id']);

            // creating the employee record
            $employee = Employee::create([
                'user_id' => $user->id,
                'branch_id' => $adminBranchId,
            ]);

            // Last statement inside the transaction: a creation that rolls back leaves no
            // line claiming an account exists. record() never throws, so it cannot roll
            // this back either. No credential of any kind goes into the metadata.
            $this->audit->record(
                AuditAction::CREATE_USER->value,
                'Users',
                (string) $user->id,
                [
                    'employee_id' => $employee->id,
                    'branch_id' => $adminBranchId,
                    'role_id' => $data['role_id'] ?? null,
                ],
            );
        });

        return true;
    }

    public function getAllStaff(): Collection
    {
        // The BelongsToBranch trait automatically adds "WHERE branch_id = ?"
        return Employee::with(['user.roles'])->get();
    }
}
