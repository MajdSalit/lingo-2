<?php

namespace App\Http\Resources\Student;

use App\Enums\LibraryFileType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseLibraryFileResource extends JsonResource
{
    /** No icon or colour column exists; both are derived from file_type. */
    private const PRESENTATION = [
        'PDF' => ['picture_as_pdf', '#EF4444'],
        'Audio' => ['audio_file', '#3B82F6'],
        'Video' => ['video_file', '#10B981'],
    ];

    public function toArray(Request $request): array
    {
        $type = $this->file_type instanceof LibraryFileType ? $this->file_type->value : $this->file_type;
        [$icon, $color] = self::PRESENTATION[$type] ?? ['insert_drive_file', '#6B7280'];

        return [
            'id' => $this->id,
            'name' => $this->file_name,
            'description' => 'Course material',               // TODO: Calculate dynamically later
            'size' => round(((int) $this->size_bytes) / 1048576, 1).'MB',
            'type' => strtolower($type),
            // Rows store a public URL, not a relative path (see FileStorageService).
            'url' => $this->path,
            'icon' => $icon,                                  // TODO: Calculate dynamically later
            'color' => $color,                                // TODO: Calculate dynamically later
        ];
    }
}
