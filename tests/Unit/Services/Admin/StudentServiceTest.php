<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Student;
use App\Models\User;
use App\Services\Admin\StudentService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Student::$fillable omits student_code, which is NOT NULL and unique,
     * so build the row with forceCreate rather than create().
     */
    private function makeStudent(string $code): Student
    {
        return Student::forceCreate([
            'user_id' => User::factory()->create()->id,
            'student_code' => $code,
        ]);
    }

    public function test_get_all_students_paginated_returns_a_page(): void
    {
        foreach (range(1, 12) as $i) {
            $this->makeStudent("STU-{$i}");
        }

        $result = (new StudentService)->getAllStudentsPaginated(8);

        $this->assertCount(8, $result->items());
        $this->assertSame(12, $result->total());
    }

    public function test_get_student_details_eager_loads_the_user(): void
    {
        $student = $this->makeStudent('STU-100');

        $result = (new StudentService)->getStudentDetails($student->id);

        $this->assertSame($student->id, $result->id);
        $this->assertTrue($result->relationLoaded('user'));
    }

    public function test_get_student_details_throws_when_missing(): void
    {
        $this->expectException(ModelNotFoundException::class);

        (new StudentService)->getStudentDetails(999999);
    }

    public function test_blacklist_student_writes_a_blacklist_row(): void
    {
        $student = $this->makeStudent('STU-200');
        $admin = Employee::forceCreate([
            'user_id' => User::factory()->create()->id,
            'branch_id' => Branch::factory()->create()->id,
        ]);

        (new StudentService)->blacklistStudent($student->id, $admin->id, 'Repeated absence');

        $this->assertDatabaseHas('student_blacklists', [
            'student_id' => $student->id,
            'admin_id' => $admin->id,
        ]);
    }

    public function test_add_note_to_student_writes_a_note_row(): void
    {
        $student = $this->makeStudent('STU-300');
        $admin = Employee::forceCreate([
            'user_id' => User::factory()->create()->id,
            'branch_id' => Branch::factory()->create()->id,
        ]);

        (new StudentService)->addNoteToStudent($student->id, $admin->id, 'Doing well.');

        $this->assertDatabaseHas('admin_student_notes', [
            'student_id' => $student->id,
            'description' => 'Doing well.',
        ]);
    }
}
