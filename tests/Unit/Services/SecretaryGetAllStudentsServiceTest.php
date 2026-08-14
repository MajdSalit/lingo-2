<?php

namespace Tests\Unit\Services;

use App\Models\Student;
use App\Models\User;
use App\Services\SecretaryServices\Student_Management\SecretaryGetAllStudentsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecretaryGetAllStudentsServiceTest extends TestCase
{
    use RefreshDatabase;

    /** Student::$fillable omits student_code, which is NOT NULL and unique. */
    private function makeStudent(string $code, array $userAttributes = []): Student
    {
        return Student::forceCreate([
            'user_id' => User::factory()->create($userAttributes)->id,
            'student_code' => $code,
        ]);
    }

    public function test_students_are_keyed_student_1_student_2_and_carry_the_next_page_url(): void
    {
        $this->makeStudent('STU-1', ['first_name' => 'Nour', 'email' => 'nour@lingo.test']);
        $this->makeStudent('STU-2');

        $result = (new SecretaryGetAllStudentsService)->Execute();

        $this->assertArrayHasKey('student-1', $result);
        $this->assertArrayHasKey('student-2', $result);
        $this->assertArrayHasKey('next_student_page_URL', $result);
        // Only two students exist, so page 1 of 10 is the last page
        $this->assertNull($result['next_student_page_URL']);
    }

    public function test_each_student_entry_exposes_the_documented_keys(): void
    {
        $this->makeStudent('STU-1', ['first_name' => 'Nour', 'email' => 'nour@lingo.test']);

        $entry = (new SecretaryGetAllStudentsService)->Execute()['student-1'];

        $this->assertSame('STU-1', $entry['student_code']);
        $this->assertSame('nour@lingo.test', $entry['email']);
        $this->assertArrayHasKey('full_name', $entry);
        $this->assertArrayHasKey('phone_number', $entry);
        // No enrolments were created, so the courses map is empty
        $this->assertSame([], $entry['courses']);
    }
}
