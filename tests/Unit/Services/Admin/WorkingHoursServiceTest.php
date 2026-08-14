<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Branch;
use App\Services\Admin\WorkingHoursService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkingHoursServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_working_hours_upserts_each_day(): void
    {
        $branch = Branch::factory()->create();

        // dayOfWeek 0 is Sunday and 5 is Friday, per the contract's numbering
        $result = (new WorkingHoursService)->editWorkingHours($branch->id, [
            ['dayOfWeek' => 0, 'openTime' => '09:00:00', 'closeTime' => '17:00:00', 'isClosed' => false],
            ['dayOfWeek' => 5, 'openTime' => null,       'closeTime' => null,       'isClosed' => true],
        ]);

        $this->assertCount(2, $result);
        $this->assertDatabaseHas('operating_hours', [
            'branch_id' => $branch->id, 'day' => 'Sunday', 'is_closed' => false,
        ]);
        $this->assertDatabaseHas('operating_hours', [
            'branch_id' => $branch->id, 'day' => 'Friday', 'is_closed' => true,
        ]);
    }

    public function test_edit_working_hours_updates_an_existing_day_rather_than_duplicating(): void
    {
        $branch = Branch::factory()->create();
        $service = new WorkingHoursService;

        $service->editWorkingHours($branch->id, [
            ['dayOfWeek' => 1, 'openTime' => '08:00:00', 'closeTime' => '16:00:00', 'isClosed' => false],
        ]);
        $service->editWorkingHours($branch->id, [
            ['dayOfWeek' => 1, 'openTime' => '10:00:00', 'closeTime' => '18:00:00', 'isClosed' => false],
        ]);

        $this->assertCount(1, $service->getWorkingHours($branch->id));
        $this->assertDatabaseHas('operating_hours', [
            'branch_id' => $branch->id, 'day' => 'Monday', 'open_hour' => '10:00:00',
        ]);
    }
}
