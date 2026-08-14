<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $adminId = DB::table('users')->whereNull('deleted_at')->value('id');

        if (! $adminId) {
            $this->command->warn('No users found. Skipping announcements.');

            return;
        }

        $now = now();

        // branch_id null = institute-wide. As with holidays, BelongsToBranch's
        // `where branch_id = X` will exclude these rows.
        $targets = collect([null])->merge(DB::table('branches')->pluck('id'));

        foreach ($targets as $branchId) {
            $announcementId = DB::table('announcements')->insertGetId([
                'branch_id' => $branchId,
                'admin_id' => $adminId,
                'title' => $branchId === null ? 'Institute-wide notice' : 'Branch notice',
                'description' => 'Registration for the new term is now open.',
                'action_payload' => json_encode(['route' => 'courses', 'params' => []]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('announcments_multimedia')->insert([
                [
                    'announcment_id' => $announcementId,
                    'media_url' => 'https://placehold.co/800x400.png',
                    'media_type' => 'image',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }
}
