<?php

namespace Tests\Feature\Student;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class StudentRouteCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** All 21 CDC endpoints exist, under v1, behind auth:sanctum. */
    public function test_every_student_route_is_registered_and_authenticated(): void
    {
        $expected = [
            'GET api/v1/courses', 'GET api/v1/faculty', 'GET api/v1/languages',
            'GET api/v1/working-hours', 'GET api/v1/courses/my-courses',
            'GET api/v1/my-course-details', 'GET api/v1/courses-completed',
            'POST api/v1/book-appointment', 'POST api/v1/renew-course',
            'GET api/v1/exams/questions', 'POST api/v1/exams/submit',
            'POST api/v1/international-exam-request', 'GET api/v1/booked-sessions',
            'GET api/v1/session-instructors', 'GET api/v1/instructor-schedule',
            'POST api/v1/book-session', 'GET api/v1/profile',
            'PUT api/v1/update-profile', 'GET api/v1/tools',
            'GET api/v1/notifications', 'POST api/v1/fcm-token',
        ];

        $registered = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $registered[$method.' '.$route->uri()] = $route->gatherMiddleware();
            }
        }

        foreach ($expected as $signature) {
            $this->assertArrayHasKey($signature, $registered, "{$signature} is not registered");
            $this->assertContains('auth:sanctum', $registered[$signature],
                "{$signature} is not behind auth:sanctum");
        }

        $this->assertCount(21, $expected);
    }
}
