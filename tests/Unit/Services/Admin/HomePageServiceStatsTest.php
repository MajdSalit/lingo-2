<?php

namespace Tests\Unit\Services\Admin;

use App\Enums\TreasuryLogType;
use App\Models\AdminTreasury;
use App\Models\AdminTreasuryLog;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Services\Admin\HomePageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Covers the figures that used to be hardcoded ('+8%', '+3', '+2', 8450.0). */
class HomePageServiceStatsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::factory()->create();
    }

    private function enrol(int $monthsAgo): StudentCourse
    {
        $at = now()->copy()->subMonths($monthsAgo)->startOfMonth()->addDays(2);

        $row = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => Student::factory()->create()->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id,
            'start_date' => $at->toDateString(), 'paid' => 0, 'total_price' => 1000,
        ]);
        $row->forceFill(['created_at' => $at])->save();

        return $row;
    }

    private function income(float $amount, int $monthsAgo): void
    {
        $at = now()->copy()->subMonths($monthsAgo)->startOfMonth()->addDays(3);
        $employee = Employee::factory()->create(['branch_id' => $this->branch->id]);

        $treasury = AdminTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $employee->id,
            'name' => 'Branch Treasury', 'balance' => 0, 'is_active' => true,
        ]);

        $log = AdminTreasuryLog::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'admin_treasury_id' => $treasury->id,
            'employee_id' => $employee->id, 'transaction_type' => TreasuryLogType::INCOME,
            'amount' => $amount, 'description' => 'Enrolment payment',
        ]);
        $log->forceFill(['created_at' => $at])->save();
    }

    public function test_total_students_counts_distinct_students_enrolled_at_the_branch(): void
    {
        $shared = Student::factory()->create();

        // The same student on two courses must count once.
        foreach ([1, 2] as $ignored) {
            StudentCourse::withoutGlobalScopes()->create([
                'student_id' => $shared->id,
                'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
                'branch_id' => $this->branch->id,
                'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 1000,
            ]);
        }
        $this->enrol(0);

        $stats = (new HomePageService)->getAdminGetHomePageStats()['statistics'];

        $this->assertSame(2, $stats['total_students']);
    }

    public function test_the_student_percentage_is_computed_not_hardcoded(): void
    {
        $this->enrol(1);                       // 1 last month
        $this->enrol(0);
        $this->enrol(0);                       // 2 this month => +100%

        $stats = (new HomePageService)->getAdminGetHomePageStats()['statistics'];

        $this->assertSame('+100%', $stats['student_increase_percentage']);
        $this->assertNotSame('+8%', $stats['student_increase_percentage']);
    }

    public function test_revenue_reads_the_admin_treasury(): void
    {
        $this->income(300000, 0);
        $this->income(100000, 1);

        $stats = (new HomePageService)->getAdminGetHomePageStats()['statistics'];

        $this->assertSame(400000.0, $stats['total_revenue']);
        $this->assertNotSame(8450.0, $stats['total_revenue']);
        // 300k this month against 100k last month.
        $this->assertSame('+200%', $stats['revenue_increase_percentage']);
    }

    public function test_a_zero_baseline_never_divides_by_zero(): void
    {
        $this->enrol(0);   // nothing last month

        $stats = (new HomePageService)->getAdminGetHomePageStats()['statistics'];

        $this->assertSame('+100%', $stats['student_increase_percentage']);
        $this->assertSame('+0%', $stats['revenue_increase_percentage']);
    }

    public function test_course_and_teacher_movement_is_an_absolute_count(): void
    {
        Course::factory()->count(3)->create(['branch_id' => $this->branch->id]);

        $stats = (new HomePageService)->getAdminGetHomePageStats()['statistics'];

        $this->assertSame('+3', $stats['active_courses_increase']);
        $this->assertSame('+0', $stats['teachers_increase']);
    }
}
