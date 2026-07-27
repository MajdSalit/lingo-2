<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLanguageRequest;
use App\Http\Resources\LanguageCollection;
use App\Interfaces\AdminInterfaces\LanguageServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LanguageController extends Controller
{
    public function __construct(private readonly LanguageServiceInterface $languageService){}

    public function getAllLanguages():JsonResponse
    {
        $allLanguages = $this->languageService->getAllLanguages();

        return response()->json([
            'status' => true,
            'message' => 'languages returned successfully!',
            'data' => (new LanguageCollection($allLanguages))->resolve()
        ], 200);
    }

    // 1. Add Language
    public function store(StoreLanguageRequest $request): JsonResponse
    {
        // FormRequest automatically validates before this line is ever reached
        $language = $this->languageService->createLanguage($request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Language created successfully!',
            'data' => $language
        ], 201); // 201 Created
    }

    // 2. Delete Language
    public function destroy(int $id): JsonResponse
    {
        try {
            $this->languageService->deleteLanguage($id);
            
            return response()->json([
                'status' => true,
                'message' => 'Language deleted successfully!'
            ], 200);

        } catch (\Exception $e) {
            // Catch our custom Foreign Key constraint exception!
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 409); // 409 Conflict
        }
    }

    // 3. Get All Courses for a Language
    public function courses(int $id): JsonResponse
    {
        $courses = $this->languageService->getLanguageCourses($id);

        // We can map this quickly to a clean array without needing a dedicated Resource file
        $formattedCourses = $courses->map(function ($course) {
            return [
                'id' => $course->id,
                'course_name' => $course->course_name,
                'level' => $course->level->name ?? 'Unassigned',
                'price' => $course->price_in_dollar . '$',
                'duration' => $course->duration . ' Months',
                'status' => $course->deleted_at ? 'InActive' : 'Active'
            ];
        });

        return response()->json([
            'status' => true,
            'message' => 'Language courses retrieved successfully!',
            'data' => $formattedCourses
        ], 200);
    }
}
