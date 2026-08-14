<?php

namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Services\Student\StudentCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentCatalogServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_featured_courses_are_limited_to_the_given_branch(): void
    {
        $mine = Branch::factory()->create();
        $other = Branch::factory()->create();

        Course::factory()->create(['branch_id' => $mine->id]);
        Course::factory()->create(['branch_id' => $other->id]);

        $courses = (new StudentCatalogService)->getFeaturedCourses($mine->id);

        $this->assertCount(1, $courses);
        $this->assertSame($mine->id, $courses->first()->branch_id);
    }

    public function test_a_null_branch_returns_courses_from_every_branch(): void
    {
        Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $this->assertCount(2, (new StudentCatalogService)->getFeaturedCourses(null));
    }

    public function test_languages_list_only_the_branches_that_teach_them(): void
    {
        $damascus = Branch::factory()->create(['name' => 'Damascus']);
        $homs = Branch::factory()->create(['name' => 'Homs']);
        $english = Language::factory()->create(['name' => 'English']);

        Course::factory()->count(3)->create(['branch_id' => $damascus->id, 'language_id' => $english->id]);
        Course::factory()->count(2)->create(['branch_id' => $homs->id, 'language_id' => $english->id]);

        $result = (new StudentCatalogService)->getLanguages()->firstWhere('name', 'English');

        $this->assertSame(5, $result->total_courses);
        $this->assertSame(
            [['id' => $damascus->id, 'name' => 'Damascus', 'courses' => 3],
                ['id' => $homs->id, 'name' => 'Homs', 'courses' => 2]],
            $result->branches_offering->all()
        );
    }

    /** courses_number is a stale counter; the real numbers come from the courses. */
    public function test_the_counts_ignore_the_stale_courses_number_column(): void
    {
        $branch = Branch::factory()->create();
        $language = Language::factory()->create(['name' => 'English', 'courses_number' => 99]);
        Course::factory()->count(2)->create(['branch_id' => $branch->id, 'language_id' => $language->id]);

        $result = (new StudentCatalogService)->getLanguages()->firstWhere('name', 'English');

        $this->assertSame(2, $result->total_courses);
    }

    public function test_a_branch_that_teaches_none_of_a_language_is_omitted(): void
    {
        $teaching = Branch::factory()->create(['name' => 'Damascus']);
        $silent = Branch::factory()->create(['name' => 'Aleppo']);
        $english = Language::factory()->create(['name' => 'English']);
        $french = Language::factory()->create(['name' => 'French']);

        Course::factory()->create(['branch_id' => $teaching->id, 'language_id' => $english->id]);
        // Aleppo teaches only French, so it must not appear under English.
        Course::factory()->create(['branch_id' => $silent->id, 'language_id' => $french->id]);

        $result = (new StudentCatalogService)->getLanguages()->firstWhere('name', 'English');

        $this->assertSame([$teaching->id], $result->branches_offering->pluck('id')->all());
    }

    public function test_a_language_taught_nowhere_is_excluded_entirely(): void
    {
        $branch = Branch::factory()->create();
        $taught = Language::factory()->create(['name' => 'English']);
        Language::factory()->create(['name' => 'Japanese']);   // no courses anywhere

        Course::factory()->create(['branch_id' => $branch->id, 'language_id' => $taught->id]);

        $names = (new StudentCatalogService)->getLanguages()->pluck('name')->all();

        $this->assertSame(['English'], $names);
    }

    public function test_inactive_and_deleted_branches_are_excluded(): void
    {
        $active = Branch::factory()->create(['name' => 'Damascus', 'is_active' => true]);
        $inactive = Branch::factory()->create(['name' => 'Closed', 'is_active' => false]);
        $deleted = Branch::factory()->create(['name' => 'Gone']);
        $english = Language::factory()->create(['name' => 'English']);

        Course::factory()->create(['branch_id' => $active->id, 'language_id' => $english->id]);
        Course::factory()->create(['branch_id' => $inactive->id, 'language_id' => $english->id]);
        Course::factory()->create(['branch_id' => $deleted->id, 'language_id' => $english->id]);
        $deleted->delete();

        $result = (new StudentCatalogService)->getLanguages()->firstWhere('name', 'English');

        $this->assertSame([$active->id], $result->branches_offering->pluck('id')->all());
        $this->assertSame(1, $result->total_courses);
    }

    public function test_soft_deleted_courses_are_not_counted(): void
    {
        $branch = Branch::factory()->create();
        $language = Language::factory()->create(['name' => 'English']);

        Course::factory()->create(['branch_id' => $branch->id, 'language_id' => $language->id]);
        Course::factory()->create(['branch_id' => $branch->id, 'language_id' => $language->id])->delete();

        $result = (new StudentCatalogService)->getLanguages()->firstWhere('name', 'English');

        $this->assertSame(1, $result->total_courses);
    }

    public function test_soft_deleted_courses_are_not_featured(): void
    {
        $branch = Branch::factory()->create();

        Course::factory()->create(['branch_id' => $branch->id]);
        Course::factory()->create(['branch_id' => $branch->id])->delete();

        $this->assertCount(1, (new StudentCatalogService)->getFeaturedCourses($branch->id));
    }
}
