<?php

namespace Tests\Feature\Admin;

use App\Interfaces\Admin\AdminPayrollServiceInterface;
use App\Interfaces\Admin\AdminReceiptServiceInterface;
use App\Interfaces\Admin\BonusServiceInterface;
use App\Interfaces\Admin\CashboxServiceInterface;
use App\Interfaces\Admin\ReportsServiceInterface;
use App\Interfaces\Admin\ScheduleServiceInterface;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The harness for the Admin `Finanace` surface: are all 27 contract URLs registered,
 * does every one of them sit behind auth:sanctum, and does every service behind them
 * survive the container.
 *
 * No RefreshDatabase — none of these touch the database, and the suite shares a single
 * MySQL `testing` schema.
 *
 * These URLs are FLAT and unprefixed (`api/getPayroll`, not `api/admin/getPayroll`)
 * because the Postman contract writes them that way. There is therefore no prefix to
 * filter the router by, which is why the list is pinned by hand rather than derived —
 * an Admin route cannot be told from any other flat route by its URI alone.
 */
class AdminRouteCoverageTest extends TestCase
{
    /**
     * The 27 endpoints of the `Finanace` collection, as `METHOD|uri`. Pinned by name so a
     * later refactor cannot silently drop or rename one: every one of these is a URL a
     * frontend has already been handed.
     *
     * Four of them delegate to already-shipped Accountant services rather than
     * reimplementing the ladder (spec §4.2); that is invisible from here, and deliberately
     * so — the contract owns the URL, the service owns the behaviour.
     *
     * If this fails, run `php artisan route:list` and change the list only when the route
     * that moved is one you meant to move.
     *
     * @var array<int, string>
     */
    private const FINANACE_ROUTES = [
        // Payroll (spec §5.1)
        'GET|api/getPayroll',
        'GET|api/getPayrollDetails/{teacherId}',
        'POST|api/approvePayrollReport/{reportId}',
        'POST|api/confirmPayrollFund/{reportId}',

        // Cashbox (spec §5.2)
        'GET|api/getCashbox',
        'POST|api/addTransaction',
        'POST|api/cashbox/handover',
        'GET|api/finance/accountant-cashbox',

        // Reports, complaints and announcements (spec §5.3)
        'GET|api/getReportsOverview',
        'GET|api/getFinancialReports',
        'GET|api/getInventoryReports',
        'GET|api/getComplaints',
        'PATCH|api/resolveComplaint/{id}',
        'GET|api/getAnnouncements',
        'POST|api/addAnnouncement',
        'PUT|api/editAnnouncement/{id}',
        'DELETE|api/deleteAnnouncement/{id}',

        // Schedule (spec §5.4)
        'GET|api/getScheduleSessions',
        'GET|api/getAppointments',
        'GET|api/getHolidays',
        'POST|api/addHoliday',

        // Registration receipts (spec §5.5)
        'GET|api/getRegistrationReceipts',
        'POST|api/sendRegistrationReceipt',

        // Bonuses (spec §5.6)
        'GET|api/getBonuses',
        'POST|api/addBonus',
        'PUT|api/editBonus/{id}',
        'DELETE|api/deleteBonus/{id}',
    ];

    public function test_every_finanace_route_is_registered(): void
    {
        $registered = collect(Route::getRoutes())
            ->flatMap(fn ($r) => array_map(fn ($m) => $m.'|'.$r->uri(), $r->methods()))
            ->all();

        foreach (self::FINANACE_ROUTES as $route) {
            $this->assertContains($route, $registered, "missing route: {$route}");
        }
    }

    /**
     * 27 is the contract's number: Payroll 4, Cashbox 4, Reports 9, Schedule 4,
     * Receipts 2, Bonuses 4. The list is also asserted to hold no duplicates, because
     * a copy-pasted line would otherwise pad the count while hiding a missing URL.
     */
    public function test_there_are_twenty_seven_of_them(): void
    {
        $this->assertCount(27, self::FINANACE_ROUTES);
        $this->assertSame(
            self::FINANACE_ROUTES,
            array_values(array_unique(self::FINANACE_ROUTES)),
            'the route list contains a duplicate'
        );
    }

    public function test_every_finanace_route_is_behind_sanctum(): void
    {
        foreach (self::FINANACE_ROUTES as $route) {
            [$method, $uri] = explode('|', $route);

            $registered = collect(Route::getRoutes())
                ->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));

            $this->assertNotNull($registered, "missing route: {$route}");

            $this->assertContains('auth:sanctum', $registered->gatherMiddleware(),
                "{$route} is not behind auth:sanctum");
        }
    }

    /**
     * A typo in a route's method name is a 500 that nobody sees until production.
     */
    public function test_every_finanace_route_resolves_its_controller_and_method(): void
    {
        foreach (self::FINANACE_ROUTES as $route) {
            [$method, $uri] = explode('|', $route);

            $registered = collect(Route::getRoutes())
                ->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));

            $action = $registered->getActionName();

            $this->assertStringContainsString('@', $action,
                "route {$uri} is not a controller action: {$action}");

            [$class, $classMethod] = explode('@', $action);

            $this->assertTrue(class_exists($class), "missing controller: {$class}");
            $this->assertTrue(method_exists($class, $classMethod), "missing method: {$class}@{$classMethod}");
        }
    }

    /**
     * The one that catches the classic failure: a service written but never registered in
     * AppServiceProvider. Since Task 10 it proves a second thing — the decorator chains
     * assemble, because resolving a decorated binding constructs every layer of
     * Logged(Cached(Base)) and a mistyped constructor dependency dies here.
     */
    public function test_every_service_is_resolvable(): void
    {
        foreach ([
            AdminPayrollServiceInterface::class,
            CashboxServiceInterface::class,
            ReportsServiceInterface::class,
            ScheduleServiceInterface::class,
            AdminReceiptServiceInterface::class,
            BonusServiceInterface::class,
        ] as $interface) {
            $this->assertTrue(interface_exists($interface),
                "{$interface} does not exist under the capital-A App namespace");

            $resolved = app($interface);

            $this->assertNotNull($resolved, "{$interface} does not resolve");
            $this->assertInstanceOf($interface, $resolved,
                "{$interface} resolved to something that does not implement it");
        }
    }
}
