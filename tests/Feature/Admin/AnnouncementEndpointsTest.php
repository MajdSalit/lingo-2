<?php

namespace Tests\Feature\Admin;

use App\Models\Announcement;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Announcement CRUD (spec §5.3).
 *
 * Two behaviours here exist nowhere else in this phase and are what these tests mostly
 * guard: the read returns the caller's branch PLUS the institute-wide rows, and the
 * response carries no pagination block at all.
 */
class AnnouncementEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Damascus']);
        $this->otherBranch = Branch::factory()->create(['name' => 'Homs']);

        $this->user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->branch->id,
        ]);

        $this->otherUser = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $this->otherUser->id, 'branch_id' => $this->otherBranch->id,
        ]);
    }

    public function test_announcements_include_global_rows_as_well_as_the_branchs(): void
    {
        Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Branch notice', 'description' => 'local']);
        Announcement::create(['branch_id' => null, 'admin_id' => $this->user->id,
            'title' => 'Institute notice', 'description' => 'global']);
        Announcement::create(['branch_id' => $this->otherBranch->id, 'admin_id' => $this->otherUser->id,
            'title' => 'Other branch', 'description' => 'not mine']);

        Sanctum::actingAs($this->user);

        $titles = collect(
            $this->getJson('/api/getAnnouncements')
                ->assertOk()
                ->assertJsonPath('message', 'Announcements retrieved successfully.')
                ->assertJsonCount(2, 'data.items')
                ->json('data.items')
        )->pluck('title')->all();

        $this->assertContains('Branch notice', $titles);
        $this->assertContains('Institute notice', $titles);
        $this->assertNotContains('Other branch', $titles);
    }

    /** The contract's example has items and NOTHING else under data. */
    public function test_the_announcements_response_carries_no_pagination_block(): void
    {
        Sanctum::actingAs($this->user);

        $data = $this->getJson('/api/getAnnouncements')->json('data');

        $this->assertSame(['items'], array_keys($data));
    }

    public function test_a_soft_deleted_announcement_is_not_listed(): void
    {
        $gone = Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Withdrawn', 'description' => 'x']);
        $gone->delete();

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getAnnouncements')->assertOk()->assertJsonCount(0, 'data.items');
    }

    /** Status is derived, not stored: a future-dated post is not live yet. */
    public function test_status_is_derived_from_the_date(): void
    {
        $live = Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Live', 'description' => 'x']);
        $live->forceFill(['created_at' => Carbon::now()->subDay()])->saveQuietly();

        $scheduled = Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Scheduled', 'description' => 'x']);
        $scheduled->forceFill(['created_at' => Carbon::now()->addWeek()])->saveQuietly();

        Sanctum::actingAs($this->user);

        $items = collect($this->getJson('/api/getAnnouncements')->json('data.items'))
            ->keyBy('title');

        $this->assertSame('Active', $items['Live']['status']);
        $this->assertSame('Inactive', $items['Scheduled']['status']);
    }

    public function test_store_stamps_the_posting_admin(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/addAnnouncement', [
            'title' => 'New English Course', 'date' => '2026-05-05', 'status' => 'Active',
            'content' => 'Registration is now open for English B2 course.',
        ])->assertOk()
            ->assertJsonPath('message', 'Announcement added successfully.')
            ->assertJsonPath('data.title', 'New English Course')
            ->assertJsonPath('data.date', '2026-05-05')
            ->assertJsonPath('data.status', 'Active')
            ->assertJsonPath('data.content', 'Registration is now open for English B2 course.');

        $this->assertDatabaseHas('announcements', [
            'title' => 'New English Course', 'admin_id' => $this->user->id,
            'branch_id' => $this->branch->id,
        ]);
    }

    public function test_store_refuses_an_announcement_with_no_title(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/addAnnouncement', [
            'date' => '2026-05-05', 'content' => 'x',
        ])->assertStatus(422);

        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_update_rewrites_the_title_content_and_date(): void
    {
        $a = Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Old', 'description' => 'old body']);

        Sanctum::actingAs($this->user);

        $this->putJson("/api/editAnnouncement/{$a->id}", [
            'title' => 'New', 'date' => '2026-06-06', 'status' => 'Active', 'content' => 'new body',
        ])->assertOk()
            ->assertJsonPath('message', 'Announcement updated successfully.')
            ->assertJsonPath('data.title', 'New')
            ->assertJsonPath('data.date', '2026-06-06');

        $this->assertDatabaseHas('announcements', [
            'id' => $a->id, 'title' => 'New', 'description' => 'new body',
        ]);
    }

    public function test_delete_is_a_soft_delete(): void
    {
        $a = Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
            'title' => 'Doomed', 'description' => 'x']);

        Sanctum::actingAs($this->user);

        $this->deleteJson("/api/deleteAnnouncement/{$a->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Announcement deleted successfully.')
            ->assertJsonPath('data.announcementId', $a->id);

        $this->assertSoftDeleted('announcements', ['id' => $a->id]);
    }

    public function test_editing_another_branchs_announcement_is_refused(): void
    {
        $foreign = Announcement::create(['branch_id' => $this->otherBranch->id,
            'admin_id' => $this->otherUser->id, 'title' => 'Theirs', 'description' => 'x']);

        Sanctum::actingAs($this->user);

        $this->putJson("/api/editAnnouncement/{$foreign->id}", [
            'title' => 'Hijacked', 'date' => '2026-05-05', 'status' => 'Active', 'content' => 'x',
        ])->assertStatus(404);

        $this->assertDatabaseHas('announcements', ['id' => $foreign->id, 'title' => 'Theirs']);
    }

    /** Readable by every branch, writable by none through this route. */
    public function test_deleting_a_global_announcement_is_refused(): void
    {
        $global = Announcement::create(['branch_id' => null, 'admin_id' => $this->otherUser->id,
            'title' => 'Institute notice', 'description' => 'x']);

        Sanctum::actingAs($this->user);

        $this->deleteJson("/api/deleteAnnouncement/{$global->id}")->assertStatus(404);

        $this->assertDatabaseHas('announcements', ['id' => $global->id, 'deleted_at' => null]);
    }

    public function test_the_announcement_routes_require_authentication(): void
    {
        $this->getJson('/api/getAnnouncements')->assertStatus(401);
        $this->postJson('/api/addAnnouncement', [])->assertStatus(401);
    }
}
