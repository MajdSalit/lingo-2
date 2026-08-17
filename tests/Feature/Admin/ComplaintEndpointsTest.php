<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Complaint;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Complaint triage (spec §5.3).
 *
 * `users.middle_name` is NOT NULL, so the fixtures pass '' rather than null; the
 * resource's array_filter drops it and the full name still comes out clean.
 */
class ComplaintEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private Employee $employee;

    private Complaint $pendingComplaint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Damascus']);
        $this->otherBranch = Branch::factory()->create(['name' => 'Homs']);

        $this->user = User::factory()->create([
            'first_name' => 'Admin', 'middle_name' => '', 'last_name' => 'User',
        ]);
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->branch->id,
        ]);

        $complainant = User::factory()->create([
            'first_name' => 'John', 'middle_name' => '', 'last_name' => 'Smith',
        ]);
        $accused = User::factory()->create([
            'first_name' => 'Sara', 'middle_name' => '', 'last_name' => 'Ali',
        ]);

        $this->pendingComplaint = Complaint::create([
            'branch_id' => $this->branch->id,
            'complainant_id' => $complainant->id, 'accused_id' => $accused->id,
            'title' => 'Noisy classroom', 'description' => 'Too loud next door.',
            'priority' => 'high', 'status' => 'pending',
        ]);

        Complaint::create([
            'branch_id' => $this->branch->id,
            'complainant_id' => $complainant->id, 'accused_id' => $accused->id,
            'title' => 'Broken projector', 'description' => 'Fixed since.',
            'priority' => 'low', 'status' => 'resolved',
        ]);

        $otherUser = User::factory()->create([
            'first_name' => 'Homs', 'middle_name' => '', 'last_name' => 'Person',
        ]);

        Complaint::create([
            'branch_id' => $this->otherBranch->id,
            'complainant_id' => $otherUser->id, 'accused_id' => $accused->id,
            'title' => 'Another branch complaint', 'description' => 'not mine',
            'priority' => 'medium', 'status' => 'pending',
        ]);
    }

    public function test_complaints_build_the_complainant_name_explicitly(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getComplaints')
            ->assertOk()
            ->assertJsonPath('message', 'Complaints retrieved successfully.')
            // User has no `name` column; a null here means someone reached for $user->name.
            ->assertJsonPath('data.items.0.userName', 'John Smith');
    }

    public function test_only_the_callers_branch_is_listed(): void
    {
        Sanctum::actingAs($this->user);

        $titles = collect($this->getJson('/api/getComplaints')->json('data.items'))
            ->pluck('subject')->all();

        $this->assertCount(2, $titles);
        $this->assertNotContains('Another branch complaint', $titles);
    }

    public function test_the_complaints_response_carries_a_pagination_block(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getComplaints')
            ->assertOk()
            ->assertJsonPath('data.pagination.totalItems', 2)
            ->assertJsonPath('data.pagination.currentPage', 1);
    }

    public function test_complaint_status_is_title_cased_from_the_enum(): void
    {
        Sanctum::actingAs($this->user);

        $statuses = collect($this->getJson('/api/getComplaints')->json('data.items'))
            ->pluck('status')->all();

        $this->assertContains('Pending', $statuses);
        $this->assertContains('Resolved', $statuses);
    }

    public function test_resolving_a_complaint_stamps_the_resolver_and_the_time(): void
    {
        Sanctum::actingAs($this->user);

        $this->patchJson("/api/resolveComplaint/{$this->pendingComplaint->id}", [
            'status' => 'Resolved',
        ])->assertOk()
            ->assertJsonPath('message', 'Complaint status updated to resolved.')
            ->assertJsonPath('data.status', 'Resolved');

        $complaint = $this->pendingComplaint->fresh();
        $this->assertSame('resolved', $complaint->status);
        // resolved_by constrains `employees`, not `users`.
        $this->assertSame($this->employee->id, $complaint->resolved_by);
        $this->assertNotNull($complaint->resolved_at);
    }

    /** resolved_at is stamped only when the ticket actually closes. */
    public function test_moving_a_complaint_to_investigating_leaves_no_closing_time(): void
    {
        Sanctum::actingAs($this->user);

        $this->patchJson("/api/resolveComplaint/{$this->pendingComplaint->id}", [
            'status' => 'Investigating',
        ])->assertOk()
            ->assertJsonPath('message', 'Complaint status updated to investigating.')
            ->assertJsonPath('data.status', 'Investigating');

        $complaint = $this->pendingComplaint->fresh();
        $this->assertSame('investigating', $complaint->status);
        $this->assertNull($complaint->resolved_at);
    }

    public function test_an_unknown_complaint_status_is_refused(): void
    {
        Sanctum::actingAs($this->user);

        $this->patchJson("/api/resolveComplaint/{$this->pendingComplaint->id}", [
            'status' => 'Vanished',
        ])->assertStatus(422);

        $this->assertSame('pending', $this->pendingComplaint->fresh()->status);
    }

    public function test_resolving_another_branchs_complaint_is_refused(): void
    {
        $foreign = Complaint::withoutGlobalScope('branch')
            ->where('branch_id', $this->otherBranch->id)->firstOrFail();

        Sanctum::actingAs($this->user);

        $this->patchJson("/api/resolveComplaint/{$foreign->id}", ['status' => 'Resolved'])
            ->assertStatus(404);

        $this->assertSame('pending', $foreign->fresh()->status);
    }

    public function test_the_complaint_routes_require_authentication(): void
    {
        $this->getJson('/api/getComplaints')->assertStatus(401);
        $this->patchJson("/api/resolveComplaint/{$this->pendingComplaint->id}", ['status' => 'Resolved'])
            ->assertStatus(401);
    }
}
