<?php

namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Student\StudentProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentProfileServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): StudentProfileService
    {
        return new StudentProfileService(new FileStorageService);
    }

    public function test_the_profile_counts_only_finished_courses(): void
    {
        $student = Student::factory()->create();
        $branch = Branch::factory()->create();

        foreach ([true, true, false] as $ended) {
            StudentCourse::withoutGlobalScopes()->create([
                'student_id' => $student->id, 'branch_id' => $branch->id,
                'course_id' => Course::factory()->create(['branch_id' => $branch->id])->id,
                'start_date' => now()->toDateString(), 'ended' => $ended,
                'paid' => 0, 'total_price' => 100,
            ]);
        }

        $this->assertSame(2, $this->service()->getProfile($student->id)['completed_count']);
    }

    public function test_certificates_are_read_through_the_students_enrolments(): void
    {
        $student = Student::factory()->create();
        $branch = Branch::factory()->create();
        $enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => $branch->id,
            'course_id' => Course::factory()->create(['branch_id' => $branch->id])->id,
            'start_date' => now()->toDateString(), 'ended' => true,
            'paid' => 0, 'total_price' => 100,
        ]);

        StudentCertificateRequest::withoutGlobalScopes()->create([
            'student_course_id' => $enrolment->id, 'branch_id' => $branch->id,
            'price' => 25000, 'status' => 'received',
        ]);

        $this->assertCount(1, $this->service()->getProfile($student->id)['certificates']);
    }

    public function test_updating_replaces_the_avatar_and_removes_the_old_file(): void
    {
        Storage::fake('public');

        $user = User::factory()->create(['first_name' => 'Old', 'last_name' => 'Name']);

        $updated = $this->service()->updateProfile(
            $user->id,
            ['first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '+963933123456'],
            UploadedFile::fake()->image('avatar.jpg')
        );

        $this->assertSame('Omar', $updated->first_name);
        $this->assertSame('+963933123456', $updated->phone_number);
        $this->assertNotNull($updated->profile_image);
        $this->assertCount(1, Storage::disk('public')->files('avatars'));
    }

    public function test_updating_without_an_avatar_leaves_the_existing_one(): void
    {
        $user = User::factory()->create(['profile_image' => 'https://example.test/old.jpg']);

        $updated = $this->service()->updateProfile(
            $user->id, ['first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '1'], null
        );

        $this->assertSame('https://example.test/old.jpg', $updated->profile_image);
    }
}
