<?php

namespace App\Services;

use App\Interfaces\AdminInterfaces\LanguageServiceInterface;
use App\Models\Language;
use Illuminate\Database\Eloquent\Collection;
use Override;

class LanguageService implements LanguageServiceInterface 
{
    #[Override]
    public function getAllLanguages(): Collection
    {
        // We use withCount() and with() to execute a maximum of 4 highly-optimized 
        // SQL queries, regardless of whether you have 3 languages or 300.
        
        return Language::with([
            'courses' => function ($query) {
                // For every course attached to these languages, eager load 
                // the specific level object (to get 'A1', 'B1') and count the students.
                $query->with('level')
                      ->withCount('students'); // Assumes a 'students' relation on the Course model
            }
        ])
        ->withCount(['levels', 'courses']) // Automatically binds 'levels_count' and 'courses_count' to the Language model
        ->get();
    }   
}