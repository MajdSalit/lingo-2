<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddTestFileRequest;
use App\Http\Requests\Admin\EditTestFileRequest;
use App\Http\Resources\Admin\LibraryFileResource;
use App\Http\Resources\Admin\PlacementTestResource;
use App\Interfaces\Admin\LibraryFileServiceInterface;
use App\Interfaces\Admin\PlacementTestServiceInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class LibraryController extends Controller
{
    public function __construct(
        private readonly LibraryFileServiceInterface $libraryFileService,
        private readonly PlacementTestServiceInterface $placementTestService,
    ) {}

    public function getAllLanguagesFiles(): JsonResponse
    {
        $files = $this->libraryFileService->getAllLanguagesFiles(10);

        // NOTE: for this endpoint only, `pagination` is a root-level sibling of `data`
        // rather than nested inside it. That is what the Postman contract documents.
        return response()->json([
            'status' => true,
            // Message string reproduces the contract's own wording, typos included.
            'message' => 'Files has beed retreived successfully.',
            'data' => LibraryFileResource::collection($files->items()),
            'pagination' => [
                'totalItems' => $files->total(),
                'pageSize' => $files->perPage(),
                'currentPage' => $files->currentPage(),
                'totalPages' => $files->lastPage(),
                'nextPageUrl' => $files->nextPageUrl(),
            ],
        ], 200);
    }

    public function getAllPlacementTestFiles(): JsonResponse
    {
        $tests = $this->placementTestService->getAllPaginated(10);

        // NOTE: unlike getAllLanguagesFiles above, this contract nests `pagination`
        // *inside* `data`, alongside `items`.
        return response()->json([
            'status' => true,
            'message' => 'Placement tests retrieved successfully.',
            'data' => [
                'items' => PlacementTestResource::collection($tests->items()),
                'pagination' => [
                    'totalItems' => $tests->total(),
                    'pageSize' => $tests->perPage(),
                    'currentPage' => $tests->currentPage(),
                    'totalPages' => $tests->lastPage(),
                    'nextPageUrl' => $tests->nextPageUrl(),
                ],
            ],
        ], 200);
    }

    public function addTestFile(AddTestFileRequest $request): JsonResponse
    {
        $test = $this->placementTestService->create(
            $request->validated(),
            ['testFile' => $request->file('test_file'),
                'answerFile' => $request->file('answer_file'),
                'mediaFile' => $request->file('media_file')]
        );

        return response()->json([
            'status' => true,
            'message' => 'Placement test created successfully.',
            'data' => new PlacementTestResource($test->load('language')),
        ], 201);
    }

    public function editTestFile(EditTestFileRequest $request, int $id): JsonResponse
    {
        try {
            $test = $this->placementTestService->update($id, $request->validated(), [
                'testFile' => $request->file('test_file'),
                'answerFile' => $request->file('answer_file'),
                'mediaFile' => $request->file('media_file'),
            ]);
        } catch (ModelNotFoundException) {
            return response()->json(['status' => false, 'message' => 'Placement test not found.'], 404);
        }

        // 201 rather than 200 — that is what the contract documents for this request.
        return response()->json([
            'status' => true,
            'message' => 'Placement test has been edited successfully.',
            'data' => new PlacementTestResource($test->load('language')),
        ], 201);
    }

    public function deleteTestFile(int $id): JsonResponse
    {
        try {
            $this->placementTestService->delete($id);
        } catch (ModelNotFoundException) {
            return response()->json(['status' => false, 'message' => 'Placement test not found.'], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Placement test has been deleted successfully.',
        ], 200);
    }
}
