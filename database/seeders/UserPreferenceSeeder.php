<?php

namespace Database\Seeders;

use App\Enums\AppearanceMode;
use App\Enums\Locale;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UserPreferenceSeeder extends Seeder
{
    public function run(): void
    {
        $userIds = DB::table('users')->whereNull('deleted_at')->pluck('id');

        if ($userIds->isEmpty()) {
            $this->command->warn('No users found. Skipping user preferences.');

            return;
        }

        $now = now();
        $locales = Locale::values();
        $appearances = AppearanceMode::values();
        $rows = [];

        foreach ($userIds as $index => $userId) {
            $rows[] = [
                'user_id' => $userId,                       // unique: one row per user
                'locale' => $locales[$index % count($locales)],
                'appearance' => $appearances[$index % count($appearances)],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('user_preferences')->insert($chunk);
        }
    }
}
