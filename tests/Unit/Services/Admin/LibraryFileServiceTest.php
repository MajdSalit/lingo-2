<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Language;
use App\Models\LibraryFile;
use App\Services\Admin\LibraryFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LibraryFileServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_paginated_files_with_language_loaded(): void
    {
        $language = Language::create(['name' => 'English']);
        LibraryFile::factory()->count(12)->create(['language_id' => $language->id]);

        $result = (new LibraryFileService)->getAllLanguagesFiles(10);

        $this->assertCount(10, $result->items());
        $this->assertSame(12, $result->total());
        $this->assertTrue($result->items()[0]->relationLoaded('language'));
    }
}
