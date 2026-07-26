<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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
}
