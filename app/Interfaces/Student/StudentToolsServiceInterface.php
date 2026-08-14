<?php

namespace App\Interfaces\Student;

use Illuminate\Database\Eloquent\Collection;

interface StudentToolsServiceInterface
{
    public function getClassSummaries(int $studentId): Collection;
}
