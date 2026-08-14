<?php

namespace App\Services\Admin;

use App\Enums\DayOfWeek;
use App\Interfaces\Admin\WorkingHoursServiceInterface;
use App\Models\OperatingHour;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Override;

class WorkingHoursService implements WorkingHoursServiceInterface
{
    /**
     * The contract numbers days 0 = Sunday .. 6 = Saturday, while App\Enums\DayOfWeek is
     * string-backed and starts at Monday. DayOfWeek is deliberately not modified; this map
     * is the only translation point (the Resource holds the inverse).
     */
    public const DAY_INDEX = [
        0 => DayOfWeek::SUNDAY,    1 => DayOfWeek::MONDAY,
        2 => DayOfWeek::TUESDAY,   3 => DayOfWeek::WEDNESDAY,
        4 => DayOfWeek::THURSDAY,  5 => DayOfWeek::FRIDAY,
        6 => DayOfWeek::SATURDAY,
    ];

    #[Override]
    public function getWorkingHours(int $branchId): Collection
    {
        // withoutGlobalScopes(): BelongsToBranch would otherwise re-filter by the
        // *authenticated* user's branch, conflicting with the explicit $branchId
        // argument and breaking entirely when no user is logged in (seeders, tests).
        return OperatingHour::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->get();
    }

    #[Override]
    public function editWorkingHours(int $branchId, array $workingHours): Collection
    {
        DB::transaction(function () use ($branchId, $workingHours) {
            foreach ($workingHours as $row) {
                OperatingHour::withoutGlobalScopes()->updateOrCreate(
                    ['branch_id' => $branchId, 'day' => self::DAY_INDEX[$row['dayOfWeek']]->value],
                    [
                        // A closed day carries no hours
                        'open_hour' => $row['isClosed'] ? null : $row['openTime'],
                        'close_hour' => $row['isClosed'] ? null : $row['closeTime'],
                        'is_closed' => $row['isClosed'],
                    ]
                );
            }
        });

        return $this->getWorkingHours($branchId);
    }
}
