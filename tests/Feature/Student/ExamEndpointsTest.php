<?php

namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\QuizQuestion;
use App\Models\QuizQuestionAnswer;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExamEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Student $student;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->student = Student::factory()->create(['user_id' => $this->user->id]);
        $branch = Branch::factory()->create();
        $this->course = Course::factory()->create(['branch_id' => $branch->id]);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function seedQuestion(string $correct = 'had had'): QuizQuestion
    {
        $question = QuizQuestion::withoutGlobalScopes()->create([
            'course_id' => $this->course->id, 'branch_id' => $this->course->branch_id,
            'question' => 'Identify the correct conditional structure.',
        ]);

        foreach (['had have', 'had had', 'would have had', 'had'] as $answer) {
            QuizQuestionAnswer::create([
                'quiz_question_id' => $question->id, 'answer' => $answer,
                'is_correct_answer' => $answer === $correct,
            ]);
        }

        return $question;
    }

    public function test_questions_are_lettered_and_carry_the_answer_key(): void
    {
        $this->seedQuestion('had had');   // index 1 => 'B'

        $this->getJson('/api/v1/exams/questions?course_id='.$this->course->id)
            ->assertOk()
            ->assertJsonPath('data.total_questions', 1)
            ->assertJsonPath('data.questions.0.correct_answer', 'B')
            ->assertJsonPath('data.questions.0.options.0.id', 'A')
            ->assertJsonPath('data.questions.0.options.1.text', 'had had');
    }

    public function test_submitting_answers_returns_the_documented_body(): void
    {
        $question = $this->seedQuestion();

        $this->postJson('/api/v1/exams/submit', [
            'exam_id' => $this->course->id,
            'answers' => [['question_id' => $question->id, 'selected_option' => 'B']],
            'time_taken_seconds' => 1200,
        ])->assertOk()->assertJson(['status' => true, 'message' => 'Exam submitted successfully.']);
    }

    public function test_submitting_rejects_a_camel_case_payload(): void
    {
        // The CDC's questionId/selectedOption are deliberately not accepted.
        $this->postJson('/api/v1/exams/submit', [
            'exam_id' => 1,
            'answers' => [['questionId' => 1, 'selectedOption' => 'B']],
            'time_taken_seconds' => 1200,
        ])->assertStatus(422);
    }

    public function test_an_international_exam_request_is_persisted(): void
    {
        $this->postJson('/api/v1/international-exam-request', ['course_id' => $this->course->id])
            ->assertStatus(201);

        $this->assertDatabaseHas('student_international_exam_requests', [
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'status' => 'pending',
        ]);
    }

    public function test_an_international_exam_request_needs_an_enrolment(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/international-exam-request', ['course_id' => $this->course->id])
            ->assertStatus(422);
    }
}
