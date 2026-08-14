<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\Student\ClassSummaryResource;
use App\Interfaces\Student\StudentToolsServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ToolsController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentToolsServiceInterface $toolsService) {}

    public function index(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Tools data retrieved successfully.',
            'data' => [
                // TODO: Calculate dynamically later — no flashcard table exists anywhere
                // in the schema, so the whole block is fixed.
                'active_flashcard' => [
                    'id' => 1,
                    'card_number' => 12,
                    'total_cards' => 45,
                    'question' => "What is the correct translation for 'Architectural Balance' in French?",
                    'options' => [
                        ['id' => 'A', 'text' => 'Equilibre architectural'],
                        ['id' => 'B', 'text' => 'Structure moderne'],
                        ['id' => 'C', 'text' => 'Design urbain'],
                        ['id' => 'D', 'text' => 'Esthétique spatiale'],
                    ],
                    'correct_answer' => 'A',
                    'correct_answer_text' => 'Equilibre architectural',
                ],
                'class_summaries' => ClassSummaryResource::collection(
                    $this->toolsService->getClassSummaries($student->id)
                ),
            ],
        ], 200);
    }
}
