<?php

namespace Database\Seeders;

use App\Enums\DayOfWeek;
use App\Models\Branch;
use App\Models\OperatingHour;
use Illuminate\Database\Seeder;

class OperatingHourSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Branch::all() as $branch) {
            foreach (DayOfWeek::cases() as $day) {
                $isClosed = $day === DayOfWeek::FRIDAY;

                // withoutGlobalScopes() is required: OperatingHour uses BelongsToBranch and
                // seeders run with no authenticated user, so the scope would match nothing.
                OperatingHour::withoutGlobalScopes()->updateOrCreate(
                    ['branch_id' => $branch->id, 'day' => $day->value],
                    [
                        'open_hour' => $isClosed ? null : '09:00:00',
                        'close_hour' => $isClosed ? null : '17:00:00',
                        'is_closed' => $isClosed,
                    ]
                );
            }
        }
    }
}
