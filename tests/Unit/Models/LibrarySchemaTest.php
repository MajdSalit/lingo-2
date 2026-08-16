<?php

namespace Tests\Unit\Models;

use App\Enums\LibraryFileType;
use App\Enums\PlacementTestStatus;
use App\Models\Branch;
use App\Models\Language;
use App\Models\LibraryFile;
use App\Models\PlacementTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LibrarySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_placement_test_belongs_to_a_language(): void
    {
        $language = Language::create(['name' => 'English']);

        // branch_id, level_id and course_id are NOT NULL foreign keys and nothing fills
        // them implicitly — BelongsToBranch only *filters reads* for an authenticated
        // user, it never sets the column on insert. The factory supplies all three, the
        // same way LibraryFileServiceTest builds its rows.
        $test = PlacementTest::factory()->create([
            'test_name' => 'English Test', 'language_id' => $language->id,
            'question_count' => 20, 'duration_minutes' => 30,
            'status' => PlacementTestStatus::ACTIVE->value,
            'test_file' => 'http://localhost/storage/placement-tests/a.pdf',
        ]);

        $this->assertSame('English', $test->language->name);
        $this->assertSame(PlacementTestStatus::ACTIVE, $test->status);
    }

    public function test_library_file_stores_size_and_type(): void
    {
        $language = Language::create(['name' => 'German']);

        // Same as above: branch_id, level_id, course_id and directory_id come from the
        // factory, since no authenticated user exists here to infer a branch from.
        $file = LibraryFile::factory()->create([
            'file_name' => 'Grammar.pdf', 'file_type' => LibraryFileType::PDF->value,
            'size_bytes' => 2097152, 'language_id' => $language->id,
            'path' => 'http://localhost/storage/library/g.pdf',
        ]);

        $this->assertSame(2097152, $file->size_bytes);
        $this->assertSame(LibraryFileType::PDF, $file->file_type);
    }

    public function test_branch_accepts_institute_details(): void
    {
        $branch = Branch::factory()->create([
            'email' => 'lingo@test.com', 'landline_number' => '12345678',
            'address' => 'Damascus', 'description' => 'Main branch',
        ]);

        $this->assertSame('lingo@test.com', $branch->fresh()->email);
    }
}
