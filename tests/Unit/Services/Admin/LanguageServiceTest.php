<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Language;
use App\Services\Admin\LanguageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LanguageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_language_persists_the_row(): void
    {
        $language = (new LanguageService)->createLanguage(['name' => 'Spanish']);

        $this->assertSame('Spanish', $language->name);
        $this->assertDatabaseHas('languages', ['name' => 'Spanish']);
    }

    public function test_get_all_languages_returns_them_with_counts(): void
    {
        Language::create(['name' => 'English']);
        Language::create(['name' => 'German']);

        $result = (new LanguageService)->getAllLanguages();

        $this->assertCount(2, $result);
        // withCount() binds these attributes; the controller/resource reads them
        $this->assertSame(0, $result->first()->courses_count);
    }

    public function test_delete_language_removes_a_language_with_no_courses(): void
    {
        $language = Language::create(['name' => 'Italian']);

        $this->assertTrue((new LanguageService)->deleteLanguage($language->id));
        $this->assertDatabaseMissing('languages', ['id' => $language->id]);
    }

    public function test_get_language_courses_returns_an_empty_collection_when_none_attached(): void
    {
        $language = Language::create(['name' => 'French']);

        $this->assertCount(0, (new LanguageService)->getLanguageCourses($language->id));
    }
}
