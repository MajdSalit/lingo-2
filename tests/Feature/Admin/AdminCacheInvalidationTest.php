<?php

namespace Tests\Feature\Admin;

use App\Models\Announcement;
use App\Models\Branch;
use App\Models\Complaint;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The decorator chains of spec §4.5, pinned from the outside.
 *
 * Every assertion here is about a SECOND request seeing (or not seeing) what the first
 * one cached, so each test writes twice on purpose. Rows written directly through the
 * model go in behind the service's back — a cached read must not see them, and that is
 * what proves the cache is live rather than that the endpoint merely works.
 *
 * `phpunit.xml` sets CACHE_DRIVER=array, which is a REAL store (ArrayStore) shared for
 * the life of the process — `remember`, `add` and `increment` all behave. It is not the
 * `null` driver, so these tests exercise the decorator rather than passing vacuously.
 * setUp() re-asserts the driver and flushes, so a stray .env or a previous test class
 * cannot make this file prove nothing.
 */
class AdminCacheInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private User $otherUser;

    private Announcement $announcement;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();

        $this->branch = Branch::factory()->create(['name' => 'Damascus']);
        $this->otherBranch = Branch::factory()->create(['name' => 'Homs']);

        // middle_name is NOT NULL on `users` — '' , never null.
        $this->user = User::factory()->create([
            'first_name' => 'Admin', 'middle_name' => '', 'last_name' => 'User',
        ]);
        Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->branch->id,
        ]);

        $this->otherUser = User::factory()->create([
            'first_name' => 'Homs', 'middle_name' => '', 'last_name' => 'Admin',
        ]);
        Employee::factory()->create([
            'user_id' => $this->otherUser->id, 'branch_id' => $this->otherBranch->id,
        ]);

        $this->announcement = Announcement::create([
            'branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Original notice', 'description' => 'x',
        ]);
    }

    public function test_the_announcement_list_is_cached(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getAnnouncements')->assertOk()->assertJsonCount(1, 'data.items');

        // Written behind the service's back — a cached read must not see it.
        Announcement::create([
            'branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Snuck in', 'description' => 'x',
        ]);

        $this->getJson('/api/getAnnouncements')->assertOk()->assertJsonCount(1, 'data.items');
    }

    public function test_adding_an_announcement_through_the_endpoint_orphans_the_cache(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

        $this->postJson('/api/addAnnouncement', [
            'title' => 'Proper', 'date' => '2026-05-05', 'status' => 'Active', 'content' => 'x',
        ])->assertOk();

        $this->getJson('/api/getAnnouncements')->assertJsonCount(2, 'data.items');
    }

    public function test_editing_an_announcement_orphans_the_cache(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getAnnouncements')->assertJsonPath('data.items.0.title', 'Original notice');

        $this->putJson("/api/editAnnouncement/{$this->announcement->id}", [
            'title' => 'Renamed', 'date' => '2026-05-05', 'status' => 'Active', 'content' => 'x',
        ])->assertOk();

        $this->getJson('/api/getAnnouncements')->assertJsonPath('data.items.0.title', 'Renamed');
    }

    public function test_deleting_an_announcement_orphans_the_cache(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

        $this->deleteJson("/api/deleteAnnouncement/{$this->announcement->id}")->assertOk();

        $this->getJson('/api/getAnnouncements')->assertJsonCount(0, 'data.items');
    }

    /**
     * The holiday calendar is the one cached read on ScheduleService, and a single write
     * has to orphan the WHOLE list rather than one page — a multi-day holiday expands
     * into one item per day and reshuffles every page after it.
     */
    public function test_adding_a_holiday_orphans_the_holiday_cache(): void
    {
        Holiday::create([
            'branch_id' => $this->branch->id, 'holiday_name' => 'Labor Day',
            'start_date' => '2026-05-01', 'end_date' => '2026-05-01',
        ]);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getHolidays')->assertOk()->assertJsonCount(1, 'data.items');

        $this->postJson('/api/addHoliday', [
            'date' => '2026-12-25', 'holidayName' => 'Christmas',
        ])->assertOk();

        $this->getJson('/api/getHolidays')->assertOk()->assertJsonCount(2, 'data.items');
    }

    /** A holiday cached for one branch must not be served to another. */
    public function test_the_holiday_cache_key_carries_the_branch(): void
    {
        Holiday::create([
            'branch_id' => $this->branch->id, 'holiday_name' => 'Labor Day',
            'start_date' => '2026-05-01', 'end_date' => '2026-05-01',
        ]);

        Sanctum::actingAs($this->user);
        $this->getJson('/api/getHolidays')->assertJsonCount(1, 'data.items');

        Sanctum::actingAs($this->otherUser);
        $this->getJson('/api/getHolidays')->assertJsonCount(0, 'data.items');
    }

    /** One branch's cached page must never be served to another branch. */
    public function test_the_announcement_cache_key_carries_the_branch(): void
    {
        Sanctum::actingAs($this->user);
        $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

        Sanctum::actingAs($this->otherUser);
        $this->getJson('/api/getAnnouncements')->assertJsonCount(0, 'data.items');
    }

    /**
     * ...and one branch's INVALIDATION must not orphan another branch's cache silently
     * either: the version counter is per-branch, so Homs keeps serving its own page.
     */
    public function test_one_branchs_write_does_not_disturb_another_branchs_cache(): void
    {
        Announcement::create([
            'branch_id' => $this->otherBranch->id, 'admin_id' => $this->otherUser->id,
            'title' => 'Homs notice', 'description' => 'x',
        ]);

        Sanctum::actingAs($this->otherUser);
        $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

        Sanctum::actingAs($this->user);
        $this->postJson('/api/addAnnouncement', [
            'title' => 'Damascus notice', 'date' => '2026-05-05', 'status' => 'Active', 'content' => 'x',
        ])->assertOk();

        // Behind Homs' back. Its cached page is still valid and must still be served.
        Announcement::create([
            'branch_id' => $this->otherBranch->id, 'admin_id' => $this->otherUser->id,
            'title' => 'Homs second', 'description' => 'x',
        ]);

        Sanctum::actingAs($this->otherUser);
        $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');
    }

    /**
     * The complaint queue is deliberately NOT cached (spec §4.5): a row written behind
     * the service's back is visible on the very next read.
     */
    public function test_complaints_are_not_cached(): void
    {
        Complaint::create([
            'branch_id' => $this->branch->id,
            'complainant_id' => $this->user->id,
            'accused_id' => $this->otherUser->id,
            'title' => 'Noisy classroom',
            'description' => 'Too loud next door.',
            'priority' => 'high',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($this->user);
        $this->getJson('/api/getComplaints')->assertOk()->assertJsonCount(1, 'data.items');

        Complaint::create([
            'branch_id' => $this->branch->id,
            'complainant_id' => $this->user->id,
            'accused_id' => $this->otherUser->id,
            'title' => 'Audio issue',
            'description' => 'The speakers cut out mid-session.',
            'priority' => 'medium',
            'status' => 'pending',
        ]);

        $this->getJson('/api/getComplaints')->assertOk()->assertJsonCount(2, 'data.items');
    }

    /** The reports overview is cached under a flat, branch-carrying key. */
    public function test_the_reports_overview_is_cached_under_its_documented_key(): void
    {
        Sanctum::actingAs($this->user);

        $this->assertFalse(Cache::has("admin_reports_overview_{$this->branch->id}"));

        $this->getJson('/api/getReportsOverview')->assertOk();

        $this->assertTrue(Cache::has("admin_reports_overview_{$this->branch->id}"));
        $this->assertFalse(Cache::has("admin_reports_overview_{$this->otherBranch->id}"));
    }

    /** The financial and inventory report keys carry the branch, the page and the filter. */
    public function test_the_report_list_keys_carry_branch_page_and_filter(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getFinancialReports')->assertOk();
        $this->assertTrue(Cache::has("admin_financial_reports_{$this->branch->id}_page_1_10"));

        $this->getJson('/api/getInventoryReports?filter=Daily')->assertOk();
        $this->assertTrue(Cache::has("admin_inventory_reports_{$this->branch->id}_Daily_page_1_10"));

        // A different window is a different report and must not reuse the same key.
        $this->assertFalse(Cache::has("admin_inventory_reports_{$this->branch->id}_Monthly_page_1_10"));
    }
}
