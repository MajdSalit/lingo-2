<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CommissionSeeder extends Seeder
{
    /** trigger_action is unique(), so these are fixed rather than generated. */
    private const RULES = [
        ['New Student Enrolment', 'student.enrolled', 'percentage', 5.00],
        ['Course Renewal', 'course.renewed', 'percentage', 3.00],
        ['Certificate Issued', 'certificate.issued', 'flat_rate', 5000.00],
        ['International Exam', 'exam.international', 'flat_rate', 10000.00],
    ];

    public function run(): void
    {
        $now = now();

        $rules = [];
        foreach (self::RULES as [$name, $trigger, $type, $value]) {
            $rules[] = [
                'name' => $name,
                'trigger_action' => $trigger,
                'calculation_type' => $type,
                'default_value' => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('commission_rules')->insert($rules);

        $ruleIds = DB::table('commission_rules')->pluck('id');
        $employees = DB::table('employees')->pluck('id');

        if ($employees->isEmpty()) {
            $this->command->warn('No employees found. Skipping commission assignments.');

            return;
        }

        $assignments = [];
        foreach ($employees as $employeeId) {
            // unique(['employee_id','commission_rule_id']) — assign each rule at most once.
            foreach ($ruleIds as $ruleId) {
                $assignments[] = [
                    'employee_id' => $employeeId,
                    'commission_rule_id' => $ruleId,
                    'override_value' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($assignments, 500) as $chunk) {
            DB::table('employee_commission_rule')->insert($chunk);
        }
    }
}
