<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * How long one session of each language runs.
 *
 * Session length is fixed per language at this institute, which is why this is a table
 * and not a column on `courses` — `courses.duration` is the course's length in months.
 * Payroll reads these minutes to report hours worked (Admin Finanace spec §3), and the
 * day schedule reads them to compute a session's end time (§5.4).
 *
 * A language with NO row here contributes 0 hours rather than a guessed 60. That is a
 * deliberate refusal to invent a number, so every language the institute teaches has to
 * appear here — which is what this seeder is for.
 */
class LanguageSessionDurationSeeder extends Seeder
{
    public function run(): void
    {
        $minutesByLanguage = [
            'English' => 60,
            'German' => 90,
            'French' => 60,
        ];

        foreach ($minutesByLanguage as $name => $minutes) {
            $languageId = DB::table('languages')->where('name', $name)->value('id');

            if ($languageId === null) {
                continue;
            }

            // updateOrInsert, not insert: language_id is unique, and re-running the
            // seeder chain over an existing database must not blow up on a duplicate.
            DB::table('language_session_durations')->updateOrInsert(
                ['language_id' => $languageId],
                ['duration_minutes' => $minutes, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }
}
