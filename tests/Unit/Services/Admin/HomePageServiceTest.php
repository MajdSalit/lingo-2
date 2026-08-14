<?php

namespace Tests\Unit\Services\Admin;

use App\Services\Admin\HomePageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomePageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_stats_return_expected_keys(): void
    {
        $stats = (new HomePageService)->getAdminGetHomePageStats();

        $this->assertArrayHasKey('statistics', $stats);
        $this->assertArrayHasKey('total_students', $stats['statistics']);
        $this->assertIsArray($stats['student_registrations']);
    }
}
