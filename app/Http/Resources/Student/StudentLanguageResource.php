<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentLanguageResource extends JsonResource
{
    /** `languages` has no flag column, so the emoji is mapped from the name. */
    private const FLAGS = [
        'English' => '🇬🇧', 'Spanish' => '🇪🇸', 'German' => '🇩🇪', 'Japanese' => '🇯🇵',
        'French' => '🇫🇷', 'Italian' => '🇮🇹', 'Chinese' => '🇨🇳', 'Arabic' => '🇸🇦',
    ];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'flag' => self::FLAGS[$this->name] ?? '🏳️',   // TODO: Calculate dynamically later
            // Derived from the courses themselves. languages.courses_number is a stale
            // counter nothing ever increments, so it is deliberately not read.
            'total_courses' => (int) $this->total_courses,
            // Only branches that actually teach this language, never an empty entry.
            'branches' => $this->branches_offering,
        ];
    }
}
