<?php

namespace App\Interfaces\Admin;

use App\Models\Holiday;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The four Schedule endpoints of the Admin "Finanace" contract (spec §5.4).
 *
 * Three fields the contract asks for do not exist in the schema, and all three are
 * resolved here rather than by a migration:
 *
 *  - `endTime`     — derived from `session_date` + the language's `duration_minutes`.
 *  - `courseCode`  — synthesised from language + level; never an identifier.
 *  - `date`        — `holidays` stores a start/end pair, so a multi-day row is
 *                    expanded into one item per day it spans.
 */
interface ScheduleServiceInterface
{
    /**
     * The branch's teacher roster plus that day's sessions.
     *
     * @return array{date: string, teachers: array<int, array<string, mixed>>, sessions: array<int, array<string, mixed>>}
     */
    public function sessions(int $branchId, string $date): array;

    public function appointments(int $branchId, int $perPage = 10): LengthAwarePaginator;

    /**
     * Holidays with every multi-day row expanded, then paginated as an expanded array.
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function holidays(int $branchId, int $perPage = 10): array;

    public function storeHoliday(int $branchId, array $data): Holiday;
}
