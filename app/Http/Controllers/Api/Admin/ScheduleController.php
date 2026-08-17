<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GetScheduleSessionsRequest;
use App\Http\Requests\Admin\StoreHolidayRequest;
use App\Http\Resources\Admin\AppointmentResource;
use App\Http\Resources\Admin\ScheduleSessionResource;
use App\Interfaces\Admin\ScheduleServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The four Schedule endpoints of the Admin "Finanace" contract (spec §5.4):
 * the day timetable, the manager's appointments, and the holiday calendar.
 *
 * Nothing here is cached — the schedule is date-keyed and changes hourly.
 */
class ScheduleController extends Controller
{
    public function __construct(private ScheduleServiceInterface $schedule) {}

    public function sessions(GetScheduleSessionsRequest $request): JsonResponse
    {
        $schedule = $this->schedule->sessions($this->branchId($request), $request->string('date')->toString());

        return response()->json([
            'status' => true,
            'message' => 'Sessions schedule retrieved successfully.',
            'data' => [
                'date' => $schedule['date'],
                'teachers' => $schedule['teachers'],
                'sessions' => ScheduleSessionResource::collection($schedule['sessions']),
            ],
        ]);
    }

    public function appointments(Request $request): JsonResponse
    {
        $appointments = $this->schedule->appointments($this->branchId($request), $request->integer('limit', 10));

        return response()->json([
            'status' => true,
            'message' => 'Appointments retrieved successfully.',
            'data' => [
                'items' => AppointmentResource::collection($appointments->items()),
                'pagination' => [
                    'totalItems' => $appointments->total(),
                    'pageSize' => $appointments->perPage(),
                    'currentPage' => $appointments->currentPage(),
                    'totalPages' => $appointments->lastPage(),
                    'nextPageUrl' => $appointments->nextPageUrl(),
                ],
            ],
        ]);
    }

    public function holidays(Request $request): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Holidays retrieved successfully.',
            // Already contract-shaped: the service paginates the EXPANDED day list, not
            // the rows, so `pagination.totalItems` counts days.
            'data' => $this->schedule->holidays($this->branchId($request), $request->integer('limit', 10)),
        ]);
    }

    public function storeHoliday(StoreHolidayRequest $request): JsonResponse
    {
        $holiday = $this->schedule->storeHoliday($this->branchId($request), $request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Holiday added successfully.',
            'data' => [
                'holidayId' => $holiday->id,
                'date' => $request->string('date')->toString(),
                'holidayName' => $holiday->holiday_name,
            ],
        ]);
    }

    /**
     * The InstituteController::branchId() pattern, reused rather than reinvented.
     * `users` has no branch_id — the branch comes from the employee profile.
     */
    private function branchId(Request $request): int
    {
        $branchId = $request->user()->employee?->branch_id;

        abort_if($branchId === null, 403, 'Your account is not linked to a branch.');

        return $branchId;
    }
}
