<?php

namespace App\Decorators\Student\StudentCatalogService;

use App\Interfaces\Student\StudentCatalogServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentCatalogService implements StudentCatalogServiceInterface
{
    public function __construct(private StudentCatalogServiceInterface $innerService) {}

    public function getFeaturedCourses(?int $branchId): Collection
    {
        // No write methods on this service, so a plain key needs no invalidation.
        return Cache::remember('student_featured_courses_'.$this->scope($branchId), 3600,
            fn () => $this->innerService->getFeaturedCourses($branchId));
    }

    public function getFacultyMembers(?int $branchId): Collection
    {
        return Cache::remember('student_faculty_'.$this->scope($branchId), 3600,
            fn () => $this->innerService->getFacultyMembers($branchId));
    }

    public function getLanguages(): Collection
    {
        // A single institute-wide key: the result does not vary by student or branch.
        return Cache::remember('student_languages', 3600,
            fn () => $this->innerService->getLanguages());
    }

    /** A student with no enrolment has no branch; 'all' keeps that a distinct cache entry. */
    private function scope(?int $branchId): string
    {
        return $branchId === null ? 'all' : (string) $branchId;
    }
}
