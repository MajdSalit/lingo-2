<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Student\StudentSessionService\CachedStudentSessionService;
use App\Interfaces\Student\StudentSessionServiceInterface;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedStudentSessionServiceTest extends TestCase
{
    public function test_booked_sessions_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(StudentSessionServiceInterface::class);
        $inner->shouldReceive('getBookedSessions')->once()->andReturn(new Collection);

        $decorator = new CachedStudentSessionService($inner);
        $decorator->getBookedSessions(7);
        $decorator->getBookedSessions(7);

        $this->addToAssertionCount(1);
    }

    /** One booking invalidates the student's list AND that instructor's free slots. */
    public function test_booking_bumps_both_version_counters(): void
    {
        $inner = Mockery::mock(StudentSessionServiceInterface::class);
        $inner->shouldReceive('bookSession')->once()->andReturn(new StudentSessionReservation);

        (new CachedStudentSessionService($inner))->bookSession(7, [
            'course_id' => 1, 'instructor_id' => 42,
            'date' => '2026-09-01', 'time' => '10:00', 'session_type' => 'virtual',
        ]);

        $this->assertGreaterThan(1, (int) Cache::get('student_sessions_version_7'));
        $this->assertGreaterThan(1, (int) Cache::get('student_instructor_schedule_version_42'));
    }

    public function test_instructor_lists_are_not_cached(): void
    {
        $inner = Mockery::mock(StudentSessionServiceInterface::class);
        // A two-row pivot lookup is cheaper than a cache round trip.
        $inner->shouldReceive('getCourseInstructors')->twice()->andReturn(new Collection);

        $decorator = new CachedStudentSessionService($inner);
        $decorator->getCourseInstructors(1);
        $decorator->getCourseInstructors(1);

        $this->addToAssertionCount(1);
    }
}
