<?php

namespace App\Interfaces\Admin;

use Illuminate\Database\Eloquent\Collection;

interface WorkingHoursServiceInterface
{
    public function getWorkingHours(int $branchId): Collection;

    /** @param array<int, array{dayOfWeek:int, openTime:?string, closeTime:?string, isClosed:bool}> $workingHours */
    public function editWorkingHours(int $branchId, array $workingHours): Collection;
}
