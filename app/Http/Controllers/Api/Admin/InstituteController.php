<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EditWorkingHoursRequest;
use App\Http\Requests\Admin\UpdateInstituteInformationRequest;
use App\Http\Resources\Admin\InstituteInformationResource;
use App\Http\Resources\Admin\WorkingHourResource;
use App\Interfaces\Admin\InstituteServiceInterface;
use App\Interfaces\Admin\WorkingHoursServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstituteController extends Controller
{
    public function __construct(
        private readonly InstituteServiceInterface $instituteService,
        private readonly WorkingHoursServiceInterface $workingHoursService,
    ) {}

    /** The admin's branch comes from their employee profile, which may be absent. */
    private function branchId(Request $request): ?int
    {
        return $request->user()->employee?->branch_id;
    }

    private function noBranchResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Unauthorized. Your account is not linked to a branch.',
        ], 403);
    }

    public function getInstituteInformation(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Institute information retrieved successfully.',
            'data' => new InstituteInformationResource(
                $this->instituteService->getInstituteInformation($branchId)
            ),
        ], 200);
    }

    public function updateInstituteInformation(UpdateInstituteInformationRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Institute information updated successfully.',
            'data' => new InstituteInformationResource(
                $this->instituteService->updateInstituteInformation($branchId, $request->validated())
            ),
        ], 200);
    }

    public function getInstituteWorkingHours(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Working hours retrieved successfully.',
            'data' => $this->workingHoursPayload(
                $this->workingHoursService->getWorkingHours($branchId)
            ),
        ], 200);
    }

    public function editInstituteWorkingHours(EditWorkingHoursRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Working hours updated successfully.',
            'data' => $this->workingHoursPayload(
                $this->workingHoursService->editWorkingHours($branchId, $request->validated()['workingHours'])
            ),
        ], 200);
    }

    /** Sorted by dayOfWeek so the array always runs Sunday -> Saturday like the contract. */
    private function workingHoursPayload(iterable $hours): array
    {
        $items = WorkingHourResource::collection($hours)
            ->toArray(request());

        usort($items, fn ($a, $b) => $a['dayOfWeek'] <=> $b['dayOfWeek']);

        return [
            'workingHours' => $items,
            'actions' => ['updateWorkingHoursUrl' => url('/api/editInstituteWorkingHours')],
        ];
    }
}
