<?php

namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\QuizQuestion;
use App\Models\QuizQuestionAnswer;
use App\Models\Student;
use App\Services\Student\StudentExamService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StudentExamServiceTest extends TestCase
{
    use RefreshDatabase;

    private function question(Course $course, string $correct): QuizQuestion
    {
        $question = QuizQuestion::withoutGlobalScopes()->create([
            'course_id' => $course->id, 'branch_id' => $course->branch_id,
            'question' => 'Pick the right one.',
        ]);

        foreach (['had have', 'had had', 'would have had', 'had'] as $answer) {
            QuizQuestionAnswer::create([
                'quiz_question_id' => $question->id,
                'answer' => $answer,
                'is_correct_answer' => $answer === $correct,
            ]);
        }

        return $question;
    }

    public function test_questions_are_scoped_to_the_requested_course(): void
    {
        $branch = Branch::factory()->create();
        $mine = Course::factory()->create(['branch_id' => $branch->id]);
        $other = Course::factory()->create(['branch_id' => $branch->id]);

        $this->question($mine, 'had had');
        $this->question($other, 'had had');

        $questions = (new StudentExamService)->getExamQuestions($mine->id, $branch->id);

        $this->assertCount(1, $questions);
        $this->assertSame($mine->id, $questions->first()->course_id);
    }

    public function test_answers_are_eager_loaded_so_the_resource_can_letter_them(): void
    {
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);
        $this->question($course, 'had had');

        $question = (new StudentExamService)->getExamQuestions($course->id, $branch->id)->first();

        $this->assertTrue($question->relationLoaded('answers'));
        $this->assertCount(4, $question->answers);
    }

    /** No attempts table exists, so a submission is logged and discarded. */
    public function test_a_submission_is_logged_rather_than_persisted(): void
    {
        Log::shouldReceive('info')->once()->withArgs(
            fn (string $message) => str_contains($message, 'Exam submission')
        );

        (new StudentExamService)->recordSubmission(Student::factory()->create()->id, [
            'exam_id' => 1,
            'answers' => [['question_id' => 1, 'selected_option' => 'B']],
            'time_taken_seconds' => 1200,
        ]);

        $this->addToAssertionCount(1);
    }
}
