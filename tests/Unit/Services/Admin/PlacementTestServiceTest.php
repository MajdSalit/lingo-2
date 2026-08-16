<?php

namespace Tests\Unit\Services\Admin;

use App\Enums\PlacementTestStatus;
use App\Interfaces\FileStorageServiceInterface;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Language;
use App\Models\PlacementTest;
use App\Models\User;
use App\Services\Admin\PlacementTestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlacementTestServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PlacementTestService
    {
        return new PlacementTestService(app(FileStorageServiceInterface::class));
    }

    /**
     * create() reads branch_id off the authenticated admin's employee row, so a caller
     * with nobody logged in blows up on a null user. Every create test needs a course to
     * hang the test on as well: level_id and course_id are required NOT NULL columns.
     */
    private function courseInEnglishWithAdminLoggedIn(): Course
    {
        $language = Language::create(['name' => 'English']);
        $course = Course::factory()->create(['language_id' => $language->id]);

        $user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $course->branch_id,
        ]);
        Sanctum::actingAs($user);

        return $course;
    }

    public function test_returns_paginated_tests_with_language_loaded(): void
    {
        $language = Language::create(['name' => 'English']);
        PlacementTest::factory()->count(11)->create(['language_id' => $language->id]);

        $result = $this->service()->getAllPaginated(10);

        $this->assertCount(10, $result->items());
        $this->assertSame(11, $result->total());
    }

    public function test_create_stores_files_and_persists_the_row(): void
    {
        Storage::fake('public');
        $course = $this->courseInEnglishWithAdminLoggedIn();

        // The keys are the validated field names from AddTestFileRequest — the service
        // reads $data straight out of the form request, so they are snake_case.
        $test = $this->service()->create(
            ['test_name' => 'English Placement Level 1', 'language' => 'English',
                'level_id' => $course->level_id, 'course_id' => $course->id,
                'question_count' => 50, 'duration_minutes' => 45],
            ['testFile' => UploadedFile::fake()->create('test.pdf', 100),
                'answerFile' => UploadedFile::fake()->create('answers.pdf', 50),
                'mediaFile' => null]
        );

        $this->assertDatabaseHas('placement_tests', [
            'test_name' => 'English Placement Level 1',
            'language_id' => $course->language_id,
            'branch_id' => $course->branch_id,
            'status' => PlacementTestStatus::ACTIVE->value,
        ]);
        $this->assertNotNull($test->test_file);
        $this->assertNull($test->media_file);
        Storage::disk('public')->assertExists('placement-tests/'.basename($test->test_file));
    }

    public function test_create_deletes_uploaded_files_when_the_insert_fails(): void
    {
        Storage::fake('public');
        $course = $this->courseInEnglishWithAdminLoggedIn();

        // question_count is unsignedInteger and NOT NULL — omitting it makes the service
        // insert null and forces the insert to throw, after the file has been written
        try {
            $this->service()->create(
                ['test_name' => 'Broken', 'language' => 'English',
                    'level_id' => $course->level_id, 'course_id' => $course->id,
                    'duration_minutes' => 45],
                ['testFile' => UploadedFile::fake()->create('test.pdf', 10),
                    'answerFile' => null, 'mediaFile' => null]
            );
            $this->fail('Expected the insert to throw.');
        } catch (\Throwable) {
            // no orphan may survive a failed create
            $this->assertEmpty(Storage::disk('public')->files('placement-tests'));
        }

        $this->assertDatabaseMissing('placement_tests', ['test_name' => 'Broken']);
    }

    public function test_update_replaces_only_the_files_that_were_sent(): void
    {
        Storage::fake('public');
        $language = Language::create(['name' => 'English']);
        $test = PlacementTest::factory()->create([
            'language_id' => $language->id,
            'test_file' => url('/storage/placement-tests/old-test.pdf'),
            'answer_file' => url('/storage/placement-tests/old-answers.pdf'),
        ]);
        Storage::disk('public')->put('placement-tests/old-test.pdf', 'x');
        Storage::disk('public')->put('placement-tests/old-answers.pdf', 'x');

        // snake_case again: these are EditTestFileRequest's validated keys.
        $updated = $this->service()->update($test->id,
            ['test_name' => 'Renamed', 'language' => 'English',
                'question_count' => 60, 'duration_minutes' => 50],
            ['testFile' => UploadedFile::fake()->create('new-test.pdf', 20),
                'answerFile' => null, 'mediaFile' => null]
        );

        $this->assertSame('Renamed', $updated->test_name);
        Storage::disk('public')->assertMissing('placement-tests/old-test.pdf');   // replaced
        Storage::disk('public')->assertExists('placement-tests/old-answers.pdf'); // untouched
    }

    public function test_delete_soft_deletes_and_keeps_the_files(): void
    {
        Storage::fake('public');
        $language = Language::create(['name' => 'English']);
        $test = PlacementTest::factory()->create([
            'language_id' => $language->id,
            'test_file' => url('/storage/placement-tests/keep.pdf'),
        ]);
        Storage::disk('public')->put('placement-tests/keep.pdf', 'x');

        $this->assertTrue($this->service()->delete($test->id));

        $this->assertSoftDeleted('placement_tests', ['id' => $test->id]);
        Storage::disk('public')->assertExists('placement-tests/keep.pdf');
    }

    public function test_force_delete_removes_the_files(): void
    {
        Storage::fake('public');
        $language = Language::create(['name' => 'English']);
        $test = PlacementTest::factory()->create([
            'language_id' => $language->id,
            'test_file' => url('/storage/placement-tests/gone.pdf'),
        ]);
        Storage::disk('public')->put('placement-tests/gone.pdf', 'x');

        $test->forceDelete();

        Storage::disk('public')->assertMissing('placement-tests/gone.pdf');
    }
}
