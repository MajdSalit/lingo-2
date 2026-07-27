<?php

namespace App\Services;

use App\Interfaces\AdminInterfaces\LanguageServiceInterface;
use App\Models\Language;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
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

    #[Override]
    public function createLanguage(array $data): Language
    {
        // Mass assignment (safely guarded by $fillable in the Model)
        return Language::create($data);
    }

    #[Override]
    public function deleteLanguage(int $id): bool
    {
        $language = Language::findOrFail($id);

        try {
            $language->delete();
            return true;
        } catch (QueryException $e) {
            // Error 23000 is MySQL's code for a Foreign Key Constraint Violation
            if ($e->getCode() === '23000') {
                throw new Exception("Cannot delete this language because there are active courses attached to it.");
            }
            throw $e; // If it's a different database error, throw it normally
        }
    }

    #[Override]
    public function getLanguageCourses(int $id): Collection
    {
        // Fetch the language and eagerly load its courses, including their levels 
        // to prevent the N+1 database trap.
        $language = Language::with(['courses.level'])->findOrFail($id);
        
        return $language->courses;
    }

}