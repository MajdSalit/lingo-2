<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExamQuestionResource extends JsonResource
{
    /** quiz_question_answers has ids, not letters; the client works in A/B/C/D. */
    private const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F'];

    public function toArray(Request $request): array
    {
        $answers = $this->answers->values();

        $options = $answers->map(fn ($answer, $index) => [
            'id' => self::LETTERS[$index] ?? (string) ($index + 1),
            'text' => $answer->answer,
        ])->all();

        $correctIndex = $answers->search(fn ($answer) => (bool) $answer->is_correct_answer);

        return [
            'id' => $this->id,
            'category' => 'General',                       // TODO: Calculate dynamically later
            'question' => $this->question,
            'quote' => null,                               // TODO: Calculate dynamically later
            'options' => $options,
            // Sent with the questions, as the contract documents, so the client can
            // reveal the answer the moment the student commits.
            'correct_answer' => $correctIndex === false ? null : (self::LETTERS[$correctIndex] ?? null),
        ];
    }
}
