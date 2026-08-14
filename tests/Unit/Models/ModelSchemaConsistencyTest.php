<?php

namespace Tests\Unit\Models;

use App\Models\Course;
use App\Models\ReservationFine;
use App\Models\Student;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherSessionPrice;
use App\Models\TeacherWorkHourSchedule;
use App\Models\User;
use App\Traits\BelongsToBranch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ModelSchemaConsistencyTest extends TestCase
{
    use RefreshDatabase;

    /** The three files whose class name did not match their filename, so PSR-4 could not load them. */
    public function test_previously_unloadable_models_now_autoload(): void
    {
        $this->assertTrue(class_exists(ReservationFine::class));
        $this->assertTrue(class_exists(TeacherSessionPrice::class));
        $this->assertTrue(class_exists(TeacherWorkHourSchedule::class));
    }

    /** A model may only mass-assign columns that actually exist. */
    public function test_fillable_columns_all_exist_on_their_table(): void
    {
        foreach ([Course::class, Teacher::class, Student::class, StudentSessionReservation::class] as $class) {
            $model = new $class;
            foreach ($model->getFillable() as $column) {
                $this->assertTrue(
                    Schema::hasColumn($model->getTable(), $column),
                    "{$class} declares fillable '{$column}' but {$model->getTable()} has no such column"
                );
            }
        }
    }

    /** BelongsToBranch emits `where <table>.branch_id = ?`, so the column must exist. */
    public function test_models_using_the_branch_trait_have_a_branch_id_column(): void
    {
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (! class_exists($class)) {
                continue;
            }
            if (! in_array(BelongsToBranch::class, class_uses_recursive($class), true)) {
                continue;
            }
            $model = new $class;
            $this->assertTrue(
                Schema::hasColumn($model->getTable(), 'branch_id'),
                "{$class} uses BelongsToBranch but {$model->getTable()} has no branch_id column"
            );
        }
    }

    /**
     * Every later task's tests call Course::factory(). It used to dereference
     * Language::inRandomOrder()->first()->id with no null guard, so it fatalled on an
     * empty database — which is exactly what RefreshDatabase gives it.
     */
    public function test_a_course_can_be_built_from_an_empty_database(): void
    {
        $course = Course::factory()->create();

        $this->assertNotNull($course->branch_id);
        $this->assertNotNull($course->language_id);
        $this->assertNotNull($course->level_id);
    }

    public function test_user_exposes_a_full_name_built_from_its_three_columns(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Omar', 'middle_name' => 'Khaled', 'last_name' => 'Alhadi',
        ]);

        $this->assertSame('Omar Khaled Alhadi', $user->full_name);
    }
}
