<?php

namespace Tests\Feature\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\CertificateRequestStatus;
use App\Enums\SessionType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\LessonPlan;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CertificateEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Course $course;

    private Student $student;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $this->branch->id,
        ]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->course = Course::factory()->create(['branch_id' => $this->branch->id]);
        $this->student = Student::factory()->create();
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 6750000,
        ]);

        Sanctum::actingAs($user);
    }

    private function certificate(): StudentCertificateRequest
    {
        return StudentCertificateRequest::withoutGlobalScopes()->create([
            'student_course_id' => $this->enrolment->id,
            'branch_id' => $this->branch->id,
            'price' => 100000,
            'status' => CertificateRequestStatus::PENDING->value,
        ]);
    }

    private function reservation(): StudentSessionReservation
    {
        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);
        $plan = LessonPlan::create([
            'teacher_id' => $teacher->id, 'plan_date' => now()->toDateString(),
        ]);

        return StudentSessionReservation::create([
            'lesson_plan_id' => $plan->id, 'student_course_id' => $this->enrolment->id,
            'session_date' => now()->toDateTimeString(),
            'session_type' => SessionType::ON_SITE->value,
            'attended' => AttendanceStatus::SCHEDULED->value,
        ]);
    }

    public function test_the_certificate_list_is_returned_for_the_branch(): void
    {
        $certificate = $this->certificate();

        $this->getJson('/api/accountant/certificates')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.0.id', $certificate->id)
            ->assertJsonPath('data.0.student_id', $this->student->id)
            ->assertJsonPath('data.0.student_code', $this->student->student_code)
            ->assertJsonPath('data.0.course_title', $this->course->course_name)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.price', 100000)
            ->assertJsonPath('pagination.total_items', 1);
    }

    public function test_the_list_can_be_filtered_by_status(): void
    {
        $this->certificate();

        $this->getJson('/api/accountant/certificates?status=received')
            ->assertOk()
            ->assertJsonPath('pagination.total_items', 0);
    }

    public function test_a_certificate_is_not_handed_over_while_a_balance_is_outstanding(): void
    {
        $certificate = $this->certificate();

        $this->putJson("/api/accountant/certificates/{$certificate->id}/status", ['status' => 'received'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('student_certificate_requests', [
            'id' => $certificate->id, 'status' => 'pending', 'delivered_at' => null,
        ]);
    }

    public function test_an_unsettled_fine_alone_holds_the_certificate_back(): void
    {
        // The course fee is settled; only the fine is open. A handover check reading
        // total_price - paid sees nothing owed and gives the certificate away.
        $this->enrolment->update(['paid' => 6750000]);
        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'student_course_id' => $this->enrolment->id,
            'amount' => 50000, 'paid_amount' => 0,
            'reason' => 'Late cancellation', 'issued_by' => $this->employee->id,
        ]);
        $certificate = $this->certificate();

        $this->putJson("/api/accountant/certificates/{$certificate->id}/status", ['status' => 'received'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_a_certificate_is_handed_over_once_everything_is_settled(): void
    {
        $this->enrolment->update(['paid' => 6750000]);
        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'student_course_id' => $this->enrolment->id,
            'amount' => 50000, 'paid_amount' => 50000,
            'reason' => 'Late cancellation, since settled', 'issued_by' => $this->employee->id,
        ]);
        $certificate = $this->certificate();

        $response = $this->putJson("/api/accountant/certificates/{$certificate->id}/status", ['status' => 'received'])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.status', 'received');

        $this->assertNotNull($response->json('data.delivered_at'));
        $this->assertDatabaseHas('student_certificate_requests', [
            'id' => $certificate->id, 'status' => 'received',
        ]);
    }

    public function test_marking_a_certificate_paid_stamps_the_date_the_money_was_taken(): void
    {
        $certificate = $this->certificate();

        $response = $this->putJson("/api/accountant/certificates/{$certificate->id}/status", ['status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertNotNull($response->json('data.paid_at'));
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $certificate = $this->certificate();

        // 'delivered' is the collection's word for it; this project stores 'received'.
        $this->putJson("/api/accountant/certificates/{$certificate->id}/status", ['status' => 'delivered'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_a_paid_up_student_is_admitted_at_the_door(): void
    {
        $this->enrolment->update(['paid' => 6750000]);
        $reservation = $this->reservation();

        $this->postJson('/api/accountant/attendance/sessions', ['reservation_id' => $reservation->id])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.is_allowed', true)
            ->assertJsonPath('data.attendance_status', 'attended');

        $this->assertDatabaseHas('student_session_reservations', [
            'id' => $reservation->id, 'attended' => 'attended',
        ]);
    }

    public function test_an_overdue_student_is_refused_with_the_balance_on_the_refusal(): void
    {
        $this->enrolment->update(['paid' => 750000, 'due_date' => now()->subDay()->toDateString()]);
        $reservation = $this->reservation();

        $this->postJson('/api/accountant/attendance/sessions', ['reservation_id' => $reservation->id])
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('data.is_allowed', false)
            ->assertJsonPath('data.attendance_status', 'blocked_unpaid')
            // The same payload as the success case, so the door screen can show the
            // figure that caused the refusal without a second round trip.
            ->assertJsonPath('data.remaining_balance_syp_new', 6000000);

        $this->assertDatabaseHas('student_session_reservations', [
            'id' => $reservation->id, 'attended' => 'scheduled',
        ]);
    }

    public function test_a_withdrawal_closes_the_enrolment_and_refunds_nothing(): void
    {
        $this->enrolment->update(['paid' => 750000]);

        $response = $this->postJson("/api/accountant/students/{$this->student->id}/withdraw", [
            'withdrawal_reason' => 'Moving abroad', 'notes' => 'Asked for the file back.',
        ])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.student_id', $this->student->id)
            ->assertJsonPath('data.refund_amount_syp_new', 0)
            ->assertJsonPath('data.withdrawal_reason', 'Moving abroad');

        $this->assertNotNull($response->json('data.withdrawn_at'));
        $this->assertDatabaseHas('student_course', [
            'id' => $this->enrolment->id, 'withdrawal_reason' => 'Moving abroad', 'ended' => true,
        ]);
        // Frozen, not refunded: the money already taken stays exactly where it was.
        $this->assertSame(750000.0, (float) $this->enrolment->fresh()->paid);
        $this->assertNotNull($this->enrolment->fresh()->withdrawn_at);
    }

    public function test_a_withdrawn_enrolment_leaves_the_dues_list(): void
    {
        $this->postJson("/api/accountant/students/{$this->student->id}/withdraw", [
            'withdrawal_reason' => 'Moving abroad',
        ])->assertOk();

        $this->getJson('/api/accountant/financials/students')
            ->assertOk()
            ->assertJsonPath('pagination.total_items', 0);
    }

    public function test_withdrawing_a_student_with_no_active_enrolment_is_refused(): void
    {
        $this->postJson("/api/accountant/students/{$this->student->id}/withdraw", [
            'withdrawal_reason' => 'Moving abroad',
        ])->assertOk();

        $this->postJson("/api/accountant/students/{$this->student->id}/withdraw", [
            'withdrawal_reason' => 'Again',
        ])->assertStatus(422)->assertJsonValidationErrors('student');
    }
}
