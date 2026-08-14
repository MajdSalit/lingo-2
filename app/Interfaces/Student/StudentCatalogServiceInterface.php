<?php

namespace App\Interfaces\Student;

use Illuminate\Database\Eloquent\Collection;

interface StudentCatalogServiceInterface
{
    /** @param  int|null  $branchId  null = institute-wide (a student with no enrolment yet) */
    public function getFeaturedCourses(?int $branchId): Collection;

    public function getFacultyMembers(?int $branchId): Collection;

    /**
     * Institute-wide: a student belongs to no branch. Each language carries the
     * branches that teach it and their per-branch course counts.
     */
    public function getLanguages(): Collection;
}
