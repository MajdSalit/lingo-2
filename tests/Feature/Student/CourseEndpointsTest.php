<?php

namespace Tests\Feature\Student;

use App\Enums\LibraryFileType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Models\LessonPlan;
use App\Models\Level;
use App\Models\libraryDirectory;
use App\Models\LibraryFile;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CourseEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Student $student;

    private Branch $branch;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->student = Student::factory()->create(['user_id' => $this->user->id]);
        $this->branch = Branch::factory()->create();
        $this->course = Course::factory()->create([
            'branch_id' => $this->branch->id, 'session_count' => 28,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function enrol(bool $ended = false, int $attended = 7): StudentCourse
    {
        return StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'ended' => $ended, 'paid' => 0, 'total_price' => 1000,
            'total_attended_sessions' => $attended,
        ]);
    }

    public function test_my_courses_reports_progress_as_attended_over_total(): void
    {
        $this->enrol(false, 21);   // 21 of 28

        $this->getJson('/api/v1/courses/my-courses')
            ->assertOk()
            ->assertJsonPath('data.0.progress', 0.75)
            ->assertJsonStructure(['data' => [['id', 'title', 'level', 'level_color',
                'schedule', 'instructor', 'progress', 'image']]]);
    }

    public function test_my_courses_omits_finished_enrolments(): void
    {
        $this->enrol(true, 28);

        $this->getJson('/api/v1/courses/my-courses')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_completed_courses_nests_the_list_under_courses(): void
    {
        $this->enrol(true, 28);

        $this->getJson('/api/v1/courses-completed')
            ->assertOk()
            ->assertJsonCount(1, 'data.courses')
            ->assertJsonStructure(['data' => ['courses' => [['id', 'title', 'completed_date',
                'grade', 'language']]]]);
    }

    public function test_course_details_splits_the_library_by_file_type(): void
    {
        $enrolment = $this->enrol();
        $lessonPlan = LessonPlan::factory()->create();

        StudentSessionReservation::create([
            'lesson_plan_id' => $lessonPlan->id, 'student_course_id' => $enrolment->id,
            'session_date' => now()->subDay(), 'dual_session' => false, 'is_fixed' => true,
            'session_type' => 'virtual', 'attended' => 'attended', 'session_content' => 'Grammar',
        ]);

        $directory = libraryDirectory::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'name' => 'Root',
        ]);

        foreach ([LibraryFileType::PDF, LibraryFileType::AUDIO] as $type) {
            LibraryFile::withoutGlobalScopes()->create([
                'branch_id' => $this->branch->id, 'course_id' => $this->course->id,
                'language_id' => Language::factory()->create()->id,
                'level_id' => Level::factory()->create()->id,
                'directory_id' => $directory->id,
                'file_name' => 'Material.'.$type->value, 'file_type' => $type->value,
                'size_bytes' => 2621440, 'path' => 'https://example.test/file',
            ]);
        }

        $this->getJson('/api/v1/my-course-details?course_id='.$this->course->id)
            ->assertOk()
            ->assertJsonPath('follow_up', true)
            ->assertJsonCount(1, 'data.attendance')
            ->assertJsonCount(1, 'data.library.documents')
            ->assertJsonCount(1, 'data.library.audio_recordings');
    }

    public function test_course_details_is_refused_for_a_course_the_student_is_not_in(): void
    {
        $this->getJson('/api/v1/my-course-details?course_id='.$this->course->id)
            ->assertStatus(404);
    }

    public function test_course_details_validates_its_query_parameter(): void
    {
        $this->getJson('/api/v1/my-course-details')->assertStatus(422);
    }

    public function test_booking_an_appointment_enrols_the_student(): void
    {
        $this->postJson('/api/v1/book-appointment', ['course_id' => $this->course->id])
            ->assertStatus(201)
            ->assertJson(['status' => true, 'message' => 'Enrolled in course successfully.']);

        $this->assertDatabaseHas('student_course', [
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
        ]);
    }

    public function test_renewing_records_a_request_against_the_enrolment(): void
    {
        $enrolment = $this->enrol();

        $this->postJson('/api/v1/renew-course?course_id='.$this->course->id)
            ->assertStatus(201);

        $this->assertDatabaseHas('course_session_renew_requests', [
            'student_course_id' => $enrolment->id, 'branch_id' => $this->branch->id,
        ]);
    }

    public function test_renewing_without_an_enrolment_is_refused(): void
    {
        $this->postJson('/api/v1/renew-course?course_id='.$this->course->id)
            ->assertStatus(422);
    }
}
