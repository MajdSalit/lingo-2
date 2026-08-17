<?php

namespace Tests\Feature\Accountant;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The harness for the Accountant API as a whole: does every route point at real
 * code, does every binding survive the container, is the cancelled currency
 * really gone, and is Secretary still byte-identical to main.
 *
 * No RefreshDatabase — none of these touch the database, and the suite shares a
 * single MySQL `testing` schema.
 */
class AccountantRouteCoverageTest extends TestCase
{
    /**
     * Interfaces whose Logged(Cached(Base)) pipeline has not been written yet. Emptied by
     * Task 8 of the inventory phase, which decorated the last two — an empty list is the
     * finished state, so do not add to it for any other reason.
     *
     * @var array<int, string>
     */
    private const NOT_YET_DECORATED = [];

    /**
     * Phase 1's 32 endpoints, verbatim from `route:list --path=accountant`.
     *
     * @var array<int, string>
     */
    private const PHASE_1_ROUTES = [
        'GET|HEAD api/accountant/certificates',
        'GET|HEAD api/accountant/financials/receipts/{id}/print',
        'GET|HEAD api/accountant/financials/students',
        'GET|HEAD api/accountant/instructors/{id}/timesheet',
        'GET|HEAD api/accountant/payroll/consolidated',
        'GET|HEAD api/accountant/payroll/deductions-log',
        'GET|HEAD api/accountant/reports/branches/comparison',
        'GET|HEAD api/accountant/reports/financial/summary',
        'GET|HEAD api/accountant/reports/students/{id}/statement',
        'GET|HEAD api/accountant/settings/exchange-rates',
        'GET|HEAD api/accountant/settings/exchange-rates/history',
        'GET|HEAD api/accountant/system/bootstrap',
        'GET|HEAD api/accountant/treasury/transactions',
        'GET|HEAD api/accountant/treasury/usd-serials',
        'GET|HEAD api/accountant/users',
        'POST api/accountant/attendance/sessions',
        'POST api/accountant/financials/instructors/{id}/payout',
        'POST api/accountant/financials/students/{id}/adjustments',
        'POST api/accountant/financials/students/{id}/payments',
        'POST api/accountant/payroll/advances',
        'POST api/accountant/payroll/consolidated/submit-for-approval',
        'POST api/accountant/reports/export',
        'POST api/accountant/students',
        'POST api/accountant/students/{id}/withdraw',
        'POST api/accountant/treasury/closures',
        'POST api/accountant/treasury/transactions',
        'POST api/accountant/treasury/transactions/{id}/reverse',
        'POST api/accountant/users',
        'PUT api/accountant/certificates/{id}/status',
        'PUT api/accountant/payroll/advances/{id}/action',
        'PUT api/accountant/settings/exchange-rates',
        'PUT api/accountant/treasury/transactions/{id}',
    ];

    /**
     * The inventory phase's 13, kept in their own list so the phase boundary survives in
     * the one place anybody checks it. Route order matters in two of these: the literal
     * `/requests/{id}/action` is registered before `/requests/{id}`, and
     * `/reconciliation/apply` before `/reconciliation`, so the literal segment wins.
     *
     * @var array<int, string>
     */
    private const PHASE_2_ROUTES = [
        'GET|HEAD api/accountant/inventory/main',
        'GET|HEAD api/accountant/inventory/branch/{branchId}',
        'POST api/accountant/inventory/requests',
        'PUT api/accountant/inventory/requests/{id}',
        'PUT api/accountant/inventory/requests/{id}/action',
        'DELETE api/accountant/inventory/requests/{id}',
        'GET|HEAD api/accountant/shipments',
        'POST api/accountant/shipments',
        'PUT api/accountant/shipments/{id}/status',
        'POST api/accountant/inventory/adjustments',
        'GET|HEAD api/accountant/inventory/reconciliation',
        'POST api/accountant/inventory/reconciliation/apply',
        'POST api/accountant/students/{id}/deliverables/claim',
    ];

    /**
     * Phase 3's nine routes, in their own list for the same reason: the phase boundary is
     * worth keeping visible in the one file anybody checks it in. This closes the
     * collection — 54 is the final number.
     *
     * @var array<int, string>
     */
    private const PHASE_3_ROUTES = [
        'GET|HEAD api/accountant/system/audit-logs',
        'GET|HEAD api/accountant/courses',
        'POST api/accountant/courses/batches',
        'GET|HEAD api/accountant/courses/{id}/contract-pdf',
        'GET|HEAD api/accountant/notifications',
        'GET|HEAD api/accountant/tasks',
        'PUT api/accountant/tasks/{id}/status',
        'POST api/accountant/system/backups',
        'GET|HEAD api/accountant/system/backups',
    ];

    /**
     * Phase 4's routes, added a task at a time and kept in their own list for the same
     * reason as the three above: the phase boundary is worth keeping visible in the one
     * file anybody checks it in. Task 2 opened it with the inventory four.
     *
     * `/inventory/branch/{branchId}/items` and `/dispense` are writes fenced to the
     * caller's own branch inside the service; `/inventory/main/items` carries no branch
     * segment because the warehouse is resolved from `branches.is_main_warehouse`.
     *
     * Task 3 added the five student-financial and registration-receipt routes. Two of
     * them are money: `/financials/fines/{id}/pay` and `/registration/receipts/{id}/collect`,
     * both fenced to the caller's own branch inside their services.
     *
     * Task 4 added the drawer count and the payroll ladder. `{period}` is the project's
     * `M-Y` form and `{id}` on the two record routes is the composite `EMP-12` / `TCH-12`
     * of spec §2.7 — teachers and staff are paid from two different tables, so a bare
     * integer names two different people and is refused. Three of these eight are
     * described by the contract as the manager's, and none of them is role-gated: this
     * API still has no authorization layer (spec §6).
     *
     * Task 5 added SIX routes for its SEVEN endpoints, and the difference is not an
     * omission. Spec §4's endpoint 22 is `GET /tasks?direction=sent` — a query parameter
     * on the `GET /tasks` already listed under PHASE_3_ROUTES, not a route of its own.
     * The plan's arithmetic counted it as new (71 -> 78, and 54 + 27 = 81 overall), so
     * the real surface is one lower at every remaining step: 77 here, 80 at the end of
     * the phase. Recorded rather than papered over — inventing a seventh URL to make the
     * total match would ship a path no contract asks for.
     *
     * Task 6 closed the phase with the dashboard's three. The DELETE is the one route on
     * this list whose verb does not describe what it does: it writes a
     * `dashboard_activity_dismissals` row and never touches `audit_logs`, which is
     * append-only by design (spec §2.8). It is listed here rather than trusted to a
     * comment in the route file because a future refactor pointing it at a destroy()
     * that really destroys would still pass every other assertion in this suite.
     *
     * @var array<int, string>
     */
    private const PHASE_4_ROUTES = [
        'POST api/accountant/inventory/branch/{branchId}/items',
        'POST api/accountant/inventory/main/items',
        'POST api/accountant/inventory/branch/{branchId}/dispense',
        'GET|HEAD api/accountant/inventory/branch/{branchId}/operations',
        'GET|HEAD api/accountant/financials/students/summary',
        'GET|HEAD api/accountant/financials/fines',
        'POST api/accountant/financials/fines/{id}/pay',
        'GET|HEAD api/accountant/registration/receipts',
        'POST api/accountant/registration/receipts/{id}/collect',
        'POST api/accountant/treasury/closures/verify',
        'PUT api/accountant/payroll/consolidated/{period}/approve',
        'PUT api/accountant/payroll/consolidated/{period}/reject',
        'POST api/accountant/payroll/consolidated/{period}/request-funds',
        'POST api/accountant/payroll/consolidated/{period}/funds-transfer',
        'PUT api/accountant/payroll/consolidated/{period}/funds-transfer/confirm',
        'PUT api/accountant/payroll/records/{id}',
        'POST api/accountant/payroll/records/{id}/pay',
        'PUT api/accountant/notifications/{id}/read',
        'POST api/accountant/notifications',
        'POST api/accountant/tasks',
        'GET|HEAD api/accountant/reports/financial/revenue-sources',
        'GET|HEAD api/accountant/reports/financial/monthly-breakdown',
        'POST api/accountant/shipments/receipts/confirm',
        'GET|HEAD api/accountant/dashboard/overview',
        'GET|HEAD api/accountant/dashboard/activities',
        'DELETE api/accountant/dashboard/activities/{id}',
    ];

    /**
     * 80 routes: Phase 1's 32, the inventory phase's 13, Phase 3's nine, and Phase 4's
     * twenty-six. **80 is the final number**, not the plan's 81 — see PHASE_4_ROUTES for
     * why one of its 27 endpoints is not a route. The
     * URIs are pinned, not just counted — a renamed path with the
     * count intact is exactly the change a bare assertCount() waves through, and every one
     * of these is a URL a frontend has already been handed.
     *
     * There is no GET /system/backups/{id} and no download: the dump lands on the
     * `local` disk, which is not web-reachable (Phase 3 spec §2.6). POST /accountant/tasks
     * was absent for three phases for a reason that expired — v4 makes the accountant a
     * sender (Phase 4 spec §2.1) — and it arrived with Task 5.
     *
     * There is no POST or PUT under /dashboard: the only thing the accountant writes
     * there is a dismissal, and its route is the DELETE (spec §2.8).
     *
     * If this fails, run `php artisan route:list --path=accountant`, and change
     * the lists only when the new routes are ones you meant to add.
     */
    public function test_the_accountant_route_surface_is_eighty_routes(): void
    {
        $expected = array_merge(
            self::PHASE_1_ROUTES, self::PHASE_2_ROUTES, self::PHASE_3_ROUTES, self::PHASE_4_ROUTES
        );
        sort($expected);

        $uris = $this->accountantRoutes()
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())
            ->sort()
            ->values()
            ->all();

        $this->assertSame($expected, $uris, "accountant route surface changed:\n".implode("\n", $uris));
        $this->assertCount(80, $uris);
    }

    /**
     * A typo in a route's method name is a 500 that nobody sees until production.
     */
    public function test_every_route_resolves_its_controller_and_method(): void
    {
        $checked = 0;

        foreach ($this->accountantRoutes() as $route) {
            $action = $route->getActionName();

            $this->assertStringContainsString('@', $action,
                "route {$route->uri()} is not a controller action: {$action}");

            [$class, $method] = explode('@', $action);

            $this->assertTrue(class_exists($class), "missing controller: {$class}");
            $this->assertTrue(method_exists($class, $method), "missing method: {$class}@{$method}");

            $checked++;
        }

        $this->assertGreaterThan(0, $checked, 'no accountant routes were checked at all');
    }

    /**
     * Resolving each binding is what catches a lowercase `use app\Interfaces\...`.
     * PHP class names are case-insensitive but ::class yields the string as
     * written, so the container key silently differs and the binding misses.
     *
     * The directory is enumerated rather than listed by hand, so an interface
     * added later cannot quietly escape the check.
     */
    public function test_every_accountant_interface_resolves_through_its_logged_decorator(): void
    {
        $files = glob(app_path('Interfaces/Accountant/*.php'));

        $this->assertNotEmpty($files, 'no interfaces found under app/Interfaces/Accountant');

        foreach ($files as $file) {
            $short = basename($file, '.php');                       // ExchangeRateServiceInterface
            $interface = 'App\\Interfaces\\Accountant\\'.$short;
            $service = preg_replace('/Interface$/', '', $short);    // ExchangeRateService

            $this->assertTrue(interface_exists($interface),
                "{$interface} does not exist under the capital-A App namespace");

            $resolved = get_class(app($interface));

            // The list is empty and meant to stay that way. It existed because the
            // inventory phase landed its services before its decorators: Tasks 3 and 5
            // bound InventoryService and ShipmentService plainly so their controllers
            // could resolve, and Task 8 wrapped both. An exempt interface was still
            // checked — against its base service — so a broken binding could not hide
            // behind the exemption.
            if (in_array($short, self::NOT_YET_DECORATED, true)) {
                $this->assertSame(
                    "App\\Services\\Accountant\\{$service}",
                    $resolved,
                    "{$interface} is exempt from the decorator check but resolved to {$resolved}"
                );

                continue;
            }

            $this->assertSame(
                "App\\Decorators\\Accountant\\{$service}\\Logged{$service}",
                $resolved,
                "{$interface} resolved to {$resolved} instead of its Logged decorator"
            );
        }
    }

    public function test_no_accountant_route_uri_mentions_the_cancelled_currency(): void
    {
        foreach ($this->accountantRoutes() as $route) {
            $this->assertStringNotContainsStringIgnoringCase('syp_old', $route->uri());
        }
    }

    /**
     * The old SYP was cancelled before a line of this API was written, so it
     * must not exist in shipped code, migrations, or the Postman collection.
     * tests/ is excluded on purpose: the assertions there name it to forbid it,
     * and so is docs/superpowers/, where the plan records *why* it was dropped.
     */
    public function test_the_cancelled_currency_appears_nowhere_in_shipped_code(): void
    {
        $needle = 'syp'.'_old';   // split so this file is not its own counter-example
        $offenders = [];

        $roots = [
            app_path(),
            base_path('routes'),
            base_path('database'),
            base_path('docs/postman'),
        ];

        foreach ($roots as $root) {
            if (! is_dir($root)) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

            foreach ($files as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'json', 'md'], true)) {
                    continue;
                }

                if (stripos((string) file_get_contents($file->getPathname()), $needle) !== false) {
                    $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $offenders,
            'the cancelled currency survives in: '.implode(', ', $offenders));
    }

    /**
     * The commit that last legitimately touched Secretary code, and the point every
     * comparison below is made against.
     *
     * It is a pinned SHA rather than `main` on purpose. These two tests originally
     * diffed the working tree against `main`, which worked only while the accountant
     * work sat on a feature branch. Once it was merged and `main` became HEAD, the
     * comparison could no longer see a single committed change — it could only catch
     * *uncommitted* edits, which is the one case that needs a guard least. The tests
     * passed for seven commits while proving nothing.
     *
     * Update this constant ONLY when the Secretary's owner changes their own code,
     * and update it deliberately.
     */
    private const SECRETARY_BASELINE = '1f3275aeea3328c1426cddbdcac4bf08b49b952c';

    /**
     * Secretary belongs to a teammate. Not one byte of its LOGIC may change.
     *
     * On 2026-08-17 the Secretary routes moved from routes/api.php to routes/secretary.php
     * (spec §4.4). A rename shows up in `git diff --name-only` as a change, so this compares
     * file CONTENTS against the baseline instead of merely noticing that a path appeared.
     * The assertion is unchanged: every Secretary file still matches the baseline exactly.
     */
    public function test_secretary_code_is_byte_identical_to_its_baseline(): void
    {
        $this->skipUnlessBaselineIsAvailable();

        $baselineFiles = array_filter(
            explode("\n", $this->git('ls-tree -r --name-only '.self::SECRETARY_BASELINE)),
            fn ($path) => stripos($path, 'secretary') !== false
        );

        foreach ($baselineFiles as $path) {
            $atBaseline = $this->git('show '.self::SECRETARY_BASELINE.':'.$path);
            $onHead = file_exists(base_path($path)) ? (string) file_get_contents(base_path($path)) : null;

            $this->assertNotNull($onHead, "Secretary file {$path} has been deleted");
            // Compared byte-for-byte, trailing newline included. `shell_exec` returns
            // git's stdout verbatim, so both sides are the exact file contents — do NOT
            // rtrim either one, or appending a blank line to a Secretary file stops
            // being a violation and this guard loses the teeth it exists for.
            $this->assertSame($atBaseline, $onHead,
                "Secretary file {$path} differs from ".self::SECRETARY_BASELINE);
        }
    }

    /**
     * The Secretary route lines, compared across the 2026-08-17 move from api.php to
     * secretary.php. Same lines, same order, new file.
     */
    public function test_the_secretary_lines_of_the_route_file_are_unchanged(): void
    {
        $this->skipUnlessBaselineIsAvailable();

        $atBaseline = $this->secretaryLines(
            $this->git('show '.self::SECRETARY_BASELINE.':routes/api.php')
        );
        $onHead = $this->secretaryLines((string) file_get_contents(base_path('routes/secretary.php')));

        $this->assertSame($atBaseline, $onHead,
            'the Secretary route lines have changed since the baseline');
    }

    /** @return Collection<int, \Illuminate\Routing\Route> */
    private function accountantRoutes(): Collection
    {
        return collect(Route::getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/accountant'))
            ->values();
    }

    /** @return array<int, string> */
    private function secretaryLines(string $contents): array
    {
        return array_values(array_filter(
            preg_split('/\R/', $contents) ?: [],
            fn ($line) => stripos($line, 'secretary') !== false
        ));
    }

    private function git(string $args): string
    {
        return (string) shell_exec('git -C '.escapeshellarg(base_path()).' '.$args.' 2>/dev/null');
    }

    /**
     * CI often clones shallow, so a commit this old is not always present there.
     * Skipping beats a red build for a reason that has nothing to do with the code.
     */
    private function skipUnlessBaselineIsAvailable(): void
    {
        if (trim($this->git('cat-file -t '.self::SECRETARY_BASELINE)) !== 'commit') {
            $this->markTestSkipped('baseline commit '.self::SECRETARY_BASELINE.' is not in this clone');
        }
    }
}
