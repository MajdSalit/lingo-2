<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\GetExamQuestionsRequest;
use App\Http\Requests\Student\InternationalExamRequestRequest;
use App\Http\Requests\Student\SubmitExamAnswersRequest;
use App\Http\Resources\Student\ExamQuestionResource;
use App\Interfaces\Student\StudentExamServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;

class ExamController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentExamServiceInterface $examService) {}

    public function questions(GetExamQuestionsRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $courseId = (int) $request->validated()['course_id'];
        $questions = $this->examService->getExamQuestions(
            $courseId, $this->resolveStudentBranchId($student)
        );

        return response()->json([
            'status' => true,
            'message' => 'Exam questions retrieved successfully.',
            'data' => [
                // No `exams` table: quiz questions hang off a course, so the course is the exam.
                'exam_id' => $courseId,                     // TODO: Calculate dynamically later
                'exam_title' => 'Course Assessment',        // TODO: Calculate dynamically later
                'total_questions' => $questions->count(),
                'questions' => ExamQuestionResource::collection($questions),
            ],
        ], 200);
    }

    public function submit(SubmitExamAnswersRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $this->examService->recordSubmission($student->id, $request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Exam submitted successfully.',
        ], 200);
    }

    public function internationalRequest(InternationalExamRequestRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        if (! $branchId = $this->resolveStudentBranchId($student)) {
            return $this->notEnrolledResponse();
        }

        $this->examService->requestInternationalExam(
            $student->id, (int) $request->validated()['course_id'], $branchId
        );

        return response()->json([
            'status' => true,
            'message' => 'International exam request submitted successfully.',
        ], 201);
    }
}
