<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QuizSeeder extends Seeder
{
    /** Mirrors the CDC's Get Exam Questions example so the response is recognisable. */
    private const BANK = [
        ['Identify the correct conditional structure for a hypothetical past situation.',
            ['had have', 'had had', 'would have had', 'had'], 1],
        ['Choose the word that best completes the sentence to convey a sense of purity.',
            ['Murky', 'Pristine', 'Stagnant', 'Turbid'], 1],
        ['Which sentence uses the present perfect continuous correctly?',
            ['I am working here for years', 'I have been working here for years',
                'I work here since years', 'I had work here for years'], 1],
        ['Select the correct passive form of "The teacher corrected the essays".',
            ['The essays corrected', 'The essays were corrected',
                'The essays have correct', 'The essays was corrected'], 1],
    ];

    public function run(): void
    {
        $courses = DB::table('courses')->pluck('branch_id', 'id');

        if ($courses->isEmpty()) {
            $this->command->warn('No courses found. Skipping Quiz seeding.');

            return;
        }

        $now = now();

        foreach ($courses as $courseId => $branchId) {
            foreach (self::BANK as [$question, $options, $correctIndex]) {
                $questionId = DB::table('quiz_questions')->insertGetId([
                    'course_id' => $courseId,
                    'branch_id' => $branchId,
                    'question' => $question,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $answers = [];
                foreach ($options as $index => $option) {
                    $answers[] = [
                        'quiz_question_id' => $questionId,
                        'answer' => $option,
                        'is_correct_answer' => $index === $correctIndex,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('quiz_question_answers')->insert($answers);
            }
        }
    }
}
