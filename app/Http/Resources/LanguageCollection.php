<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class LanguageCollection extends ResourceCollection
{
    /**
     * Transform the resource collection into an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray(Request $request): array
    {
        // 1. keyBy('name') turns the standard array into a JSON object 
        // keyed by the language name (e.g., "English": { ... })
        return $this->collection->keyBy('name')->map(function ($language) {
            return [
                'Levels count'  => $language->levels_count,
                'Courses count' => $language->courses_count,
                'Status'        => 'Active', // Hardcoded as languages don't have an is_active column
                
                // 2. We do the exact same keyBy for the nested courses
                'courses' => $language->courses->keyBy(function ($course) use ($language) {
                    // Dynamically generates "English A1", "German B2", etc.
                    return $language->name . ' ' . ($course->level->name ?? '');
                })->map(function ($course) {
                    // 3. Map the exact fields requested by the CDC
                    return [
                        'id'             => $course->id,
                        'level'          => $course->level->name ?? '',
                        'duration'       => $course->duration . ' Months',
                        'students count' => $course->students_count,
                        // If it has a deleted_at timestamp, it's InActive. Otherwise Active.
                        'Status'         => $course->deleted_at ? 'InActive' : 'Active', 
                    ];
                })
            ];
        })->toArray();
    }
}
