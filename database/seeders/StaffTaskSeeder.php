<?php

namespace Database\Seeders;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The accountant's inbox. Tasks arrive from another role — there is no POST /tasks in the
 * contract (spec §2.5) — so this is the one workflow table the seeder fills: without
 * rows, GET /tasks has nothing to return and neither endpoint can be exercised at all.
 *
 * Senders are teacher-role employees where the branch has one, matching the contract's
 * example (senderRole: teacher). One task per branch is left unassigned, which the schema
 * reads as "addressed to the whole branch" rather than "awaiting triage", and the three
 * statuses and three priorities each appear at least once.
 */
class StaffTaskSeeder extends Seeder
{
    /** [title, description, priority, status, due in days (null = no date), assigned] */
    private const TASKS = [
        [
            'Reconcile the branch cash drawer',
            'Count the drawer against the closing figure and file the variance note.',
            TaskPriority::HIGH, TaskStatus::PENDING, 2, true,
        ],
        [
            'Chase the overdue tuition balances',
            'Several enrolments are past their due date. Contact the students before the next session.',
            TaskPriority::MEDIUM, TaskStatus::IN_PROGRESS, 7, true,
        ],
        [
            'Submit the monthly payroll sheet',
            'Send the consolidated sheet for approval once the instructor payouts are settled.',
            TaskPriority::HIGH, TaskStatus::COMPLETED, -3, true,
        ],
        [
            'Restock the stationery shelf',
            'The branch is low on notebooks and pens. Raise a supply request to the main warehouse.',
            TaskPriority::LOW, TaskStatus::PENDING, null, false,
        ],
    ];

    public function run(): void
    {
        $branchIds = DB::table('employees')->distinct()->orderBy('branch_id')->pluck('branch_id');

        if ($branchIds->isEmpty()) {
            $this->command->warn('No employees found. Skipping staff task seeding.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($branchIds as $branchId) {
            $employeeIds = DB::table('employees')->where('branch_id', $branchId)->orderBy('id')->pluck('id');
            $senderId = $this->employeeWithRole($branchId, 'Teacher') ?? $employeeIds->first();
            // The accountant is the one being asked; anyone else at the branch will do
            // when the role has no employee here.
            $assigneeId = $this->employeeWithRole($branchId, 'Accountant')
                ?? $employeeIds->first(fn ($id) => $id !== $senderId)
                ?? $employeeIds->first();

            foreach (self::TASKS as [$title, $description, $priority, $status, $dueInDays, $assigned]) {
                $rows[] = [
                    'branch_id' => $branchId,
                    'title' => $title,
                    'description' => $description,
                    'sender_employee_id' => $senderId,
                    'assignee_employee_id' => $assigned ? $assigneeId : null,
                    'due_date' => $dueInDays === null ? null : $now->copy()->addDays($dueInDays)->toDateString(),
                    'priority' => $priority->value,
                    'status' => $status->value,
                    'completed_at' => $status === TaskStatus::COMPLETED ? $now->copy()->subDays(2) : null,
                    'created_at' => $now->copy()->subDays(5),
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('staff_tasks')->insert($chunk);
        }
    }

    /** Roles hang off users, not employees, so this walks employees -> role_user -> roles. */
    private function employeeWithRole(int $branchId, string $role): ?int
    {
        $id = DB::table('employees')
            ->join('role_user', 'employees.user_id', '=', 'role_user.user_id')
            ->join('roles', 'role_user.role_id', '=', 'roles.id')
            ->where('employees.branch_id', $branchId)
            ->where('roles.name', $role)
            ->orderBy('employees.id')
            ->value('employees.id');

        return $id === null ? null : (int) $id;
    }
}
