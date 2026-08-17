<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The route split of spec §4.3 must change no URL. This asserts the properties that
 * would break if a group gained a prefix or a file were forgotten in
 * RouteServiceProvider — which is the failure mode a split invites.
 */
class RouteSplitParityTest extends TestCase
{
    public function test_every_role_route_file_is_loaded(): void
    {
        foreach (['admin', 'accountant', 'student', 'secretary'] as $file) {
            $this->assertFileExists(base_path("routes/{$file}.php"));
        }

        $uris = collect(Route::getRoutes())->map(fn ($r) => $r->uri())->all();

        // One landmark URL from each file. If a file is not loaded, its landmark is gone.
        $this->assertContains('api/getAllLanguages', $uris);              // admin.php
        $this->assertContains('api/accountant/system/bootstrap', $uris);  // accountant.php
        $this->assertContains('api/v1/getHomePage', $uris);               // student.php
        $this->assertContains('api/getAllStudents', $uris);               // secretary.php
    }

    public function test_no_route_gained_an_admin_prefix(): void
    {
        $uris = collect(Route::getRoutes())->map(fn ($r) => $r->uri())->all();

        foreach ($uris as $uri) {
            $this->assertStringStartsNotWith('api/admin/', $uri,
                "the split must not prefix Admin routes — {$uri} did");
        }
    }

    public function test_the_admin_routes_are_still_behind_sanctum(): void
    {
        $route = collect(Route::getRoutes())
            ->first(fn ($r) => $r->uri() === 'api/getAllLanguages');

        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
    }
}
