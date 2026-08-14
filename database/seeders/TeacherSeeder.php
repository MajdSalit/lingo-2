<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherSeeder extends Seeder
{
    public function run(): void
    {
        // 18 teachers exactly. Looked up by NAME, not by a hardcoded id: roles are
        // created with Role::create(), and MySQL does not roll back auto-increment, so
        // on a second seed within the same connection the Teacher role is no longer id 2.
        $teacherRoleId = DB::table('roles')->where('name', 'Teacher')->value('id');

        $teacherUserIds = $teacherRoleId
            ? DB::table('role_user')->where('role_id', $teacherRoleId)->pluck('user_id')
            : collect();

        if ($teacherUserIds->isEmpty()) {
            $this->command->warn('No users found with the Teacher role. Skipping Teacher seeding.');

            return;
        }

        // teachers.employee_id points at `employees`, not `users`. The previous version
        // inserted the user id directly, which only lined up by coincidence.
        $employeeIdByUser = DB::table('employees')
            ->whereIn('user_id', $teacherUserIds)
            ->pluck('id', 'user_id');

        $now = now();
        $pivotData = [];

        foreach ($teacherUserIds as $userId) {
            if (! isset($employeeIdByUser[$userId])) {
                continue;   // a teacher with no employee profile cannot be seeded
            }

            $pivotData[] = [
                'employee_id' => $employeeIdByUser[$userId],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($pivotData === []) {
            $this->command->warn('No employee profiles found for teacher users. Skipping Teacher seeding.');

            return;
        }

        DB::table('teachers')->insert($pivotData);
    }
}
