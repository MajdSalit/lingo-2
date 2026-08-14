<?php

namespace Tests\Unit\Services;

use App\Services\FileStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FileStorageServiceTest extends TestCase
{
    public function test_store_puts_file_on_public_disk_and_returns_url(): void
    {
        Storage::fake('public');
        $service = new FileStorageService;

        // create() rather than image(): image() needs the GD extension, which is not
        // guaranteed locally or in CI. The service only ever sees an UploadedFile.
        $url = $service->store(
            UploadedFile::fake()->create('poster.jpg', 100, 'image/jpeg'),
            'placement-tests'
        );

        $this->assertStringContainsString('/storage/placement-tests/', $url);
        Storage::disk('public')->assertExists(
            str_replace('/storage/', '', parse_url($url, PHP_URL_PATH))
        );
    }

    public function test_delete_removes_a_previously_stored_file(): void
    {
        Storage::fake('public');
        $service = new FileStorageService;
        $url = $service->store(UploadedFile::fake()->create('notes.pdf', 10), 'library');

        $this->assertTrue($service->delete($url));
        Storage::disk('public')->assertMissing(
            str_replace('/storage/', '', parse_url($url, PHP_URL_PATH))
        );
    }
}
