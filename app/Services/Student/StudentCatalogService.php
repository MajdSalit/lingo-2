<?php

namespace App\Services\Student;

use App\Interfaces\Student\StudentCatalogServiceInterface;
use App\Models\Course;
use App\Models\Language;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Collection;
use Override;

class StudentCatalogService implements StudentCatalogServiceInterface
{
    /** How many courses the home screen shows. */
    private const FEATURED_LIMIT = 10;

    /**
     * withoutGlobalScopes() on the outer query AND on every branch-scoped relation.
     * BelongsToBranch pins reads to the authenticated user's employee.branch_id, and
     * EmployeeSeeder gives students an employee row too — so the scope really does fire
     * for a student request. The branch filter is applied by hand instead.
     */
    #[Override]
    public function getFeaturedCourses(?int $branchId): Collection
    {
        return Course::withoutGlobalScope('branch')
            ->with([
                'language',
                'level',
                'teachers',
                'teachers.employee' => fn ($query) => $query->withoutGlobalScope('branch'),
                'teachers.employee.user',
            ])
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->orderByDesc('id')
            ->limit(self::FEATURED_LIMIT)
            ->get();
    }

    #[Override]
    public function getFacultyMembers(?int $branchId): Collection
    {
        return Teacher::with([
            'employee' => fn ($query) => $query->withoutGlobalScope('branch'),
            'employee.user',
            'courses' => fn ($query) => $query->withoutGlobalScope('branch'),
            'courses.language',
        ])
            ->when($branchId, fn ($query) => $query->whereHas(
                'courses',
                fn ($courses) => $courses->withoutGlobalScope('branch')
                    ->where('teacher_courses.branch_id', $branchId)
            ))
            ->get();
    }

    /**
     * A student belongs to no branch, so this is deliberately institute-wide: every
     * language is returned with the branches that actually teach it and how many
     * courses of that language each of those branches runs.
     *
     * Nothing empty is returned — a branch with no courses in a language is left out,
     * and a language taught nowhere is left out entirely.
     *
     * `languages.courses_number` is ignored: it is a denormalised counter nothing in
     * the codebase ever increments, so it is whatever an admin typed (default 0).
     */
    #[Override]
    public function getLanguages(): Collection
    {
        // One grouped query rather than a query per language.
        // withoutGlobalScope('branch') and not withoutGlobalScopes(): the latter would
        // also drop SoftDeletes and count deleted courses.
        $countsByLanguage = Course::withoutGlobalScope('branch')
            ->join('branches', 'branches.id', '=', 'courses.branch_id')
            ->whereNull('branches.deleted_at')
            ->where('branches.is_active', true)
            ->selectRaw('courses.language_id as language_id, courses.branch_id as branch_id, '
                .'branches.name as branch_name, count(*) as courses_count')
            ->groupBy('courses.language_id', 'courses.branch_id', 'branches.name')
            ->orderBy('branches.name')
            ->get()
            ->groupBy('language_id');

        if ($countsByLanguage->isEmpty()) {
            return Language::query()->whereRaw('1 = 0')->get();
        }

        // whereIn drops any language no active branch teaches.
        $languages = Language::whereIn('id', $countsByLanguage->keys())
            ->orderBy('name')
            ->get();

        foreach ($languages as $language) {
            $rows = $countsByLanguage->get($language->id, collect());

            $language->setAttribute('branches_offering', $rows->map(fn ($row) => [
                'id' => (int) $row->branch_id,
                'name' => $row->branch_name,
                'courses' => (int) $row->courses_count,
            ])->values());

            $language->setAttribute('total_courses', (int) $rows->sum('courses_count'));
        }

        return $languages;
    }
}
