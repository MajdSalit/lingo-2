<?php

namespace Tests\Feature\Accountant;

use App\Enums\StaffNotificationType;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Accountant\StaffNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The accountant's inbox over HTTP: the notification feed, the task list, and the one
 * write that acknowledges a task.
 *
 * Where the notifications come from is pinned in StaffNotificationGenerationTest; what is
 * asserted here is what only the HTTP layer can get wrong — the envelope, the root-level
 * pagination block, the ordering, the branch rules of spec §4.1, and the cache keys of
 * spec §5 keeping two branches apart.
 *
 * **There is no POST /tasks test because there is no POST /tasks** (spec §2.5): tasks
 * arrive from another role's API, which is why StaffTaskSeeder exists and why this file
 * builds its fixture with the model directly.
 *
 * Every refusal is asserted twice: the code AND the row being untouched.
 */
class StaffFeedEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $damascus;

    private Branch $aleppo;

    private User $user;

    private Employee $employee;

    private Employee $sender;

    private StaffTask $ownTask;

    private StaffTask $foreignTask;

    protected function setUp(): void
    {
        parent::setUp();

        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->aleppo = Branch::factory()->create(['name' => 'Aleppo']);

        $this->user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->damascus->id,
        ]);

        // The sender is a teacher, matching the contract's `senderRole: teacher`, and
        // their role hangs off the USER through role_user — there is nowhere else in this
        // schema to answer that from.
        $senderUser = User::factory()->create([
            'first_name' => 'Nour', 'middle_name' => 'Adnan', 'last_name' => 'Sabbagh',
        ]);
        $senderUser->roles()->attach(Role::create(['name' => 'Teacher'])->id);
        $this->sender = Employee::factory()->create([
            'user_id' => $senderUser->id, 'branch_id' => $this->damascus->id,
        ]);

        $this->ownTask = $this->task($this->damascus, 'Reconcile the branch cash drawer');
        $this->foreignTask = $this->task($this->aleppo, 'Aleppo: chase the overdue balances');

        Sanctum::actingAs($this->user);
    }

    private function task(Branch $branch, string $title, TaskStatus $status = TaskStatus::PENDING): StaffTask
    {
        return StaffTask::create([
            'branch_id' => $branch->id,
            'title' => $title,
            'description' => 'Raised by the branch teacher.',
            'sender_employee_id' => $this->sender->id,
            'assignee_employee_id' => $this->employee->id,
            'due_date' => now()->addDays(2)->toDateString(),
            'priority' => TaskPriority::HIGH->value,
            'status' => $status->value,
        ]);
    }

    private function notification(Branch $branch, string $title, ?string $readAt = null): StaffNotification
    {
        return StaffNotification::create([
            'branch_id' => $branch->id,
            'type' => StaffNotificationType::LOW_STOCK->value,
            'title' => $title,
            'message' => $title.' — raise a supply request.',
            'entity_name' => 'InventoryItems',
            'entity_id' => '1',
            'read_at' => $readAt,
        ]);
    }

    // ---- GET /accountant/notifications -------------------------------------------------

    public function test_the_feed_answers_with_the_envelope_and_the_branchs_notifications(): void
    {
        $mine = $this->notification($this->damascus, 'Low stock: Headway Elementary');
        $this->notification($this->aleppo, 'Low stock: Aleppo dictionaries');

        $this->getJson('/api/accountant/notifications')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Notifications retrieved successfully.')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('data.0.type', 'low_stock')
            ->assertJsonPath('data.0.title', 'Low stock: Headway Elementary')
            ->assertJsonPath('data.0.entity_name', 'InventoryItems')
            ->assertJsonPath('data.0.is_read', false)
            ->assertJsonPath('data.0.read_at', null)
            // Root-level sibling of `data`, matching the rest of the Accountant API.
            ->assertJsonPath('pagination.total_items', 1)
            ->assertJsonPath('pagination.page_size', 15)
            ->assertJsonPath('pagination.current_page', 1);
    }

    /**
     * Unread first, then newest first. The feed is a worklist rather than a timeline: a
     * shelf that went low on Monday and has not been dealt with belongs above Tuesday's
     * read line.
     */
    public function test_unread_notifications_come_first_and_then_the_newest(): void
    {
        $oldestUnread = $this->notification($this->damascus, 'A');
        $newestRead = $this->notification($this->damascus, 'B', readAt: now()->toDateTimeString());
        $newestUnread = $this->notification($this->damascus, 'C');

        $this->getJson('/api/accountant/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.id', $newestUnread->id)
            ->assertJsonPath('data.1.id', $oldestUnread->id)
            ->assertJsonPath('data.2.id', $newestRead->id);
    }

    /**
     * Spec §6 case 10 for the notification key: two branches must not share a cached page,
     * which they would if the key did not carry the branch.
     */
    public function test_each_branch_reads_its_own_feed_and_never_the_others_cached_page(): void
    {
        $this->notification($this->damascus, 'Damascus low stock');
        $this->notification($this->aleppo, 'Aleppo low stock');

        // Damascus reads first, which is what puts a page in the cache.
        $this->getJson('/api/accountant/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Damascus low stock');

        Sanctum::actingAs($this->accountantAt($this->aleppo));

        $this->getJson('/api/accountant/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Aleppo low stock');
    }

    /**
     * The bump that no decorator can do for itself: `low_stock` and `unpaid_student` rows
     * are written by StaffNotifier from outside this pipeline, so the counter is bumped
     * there. Without it the branch would keep being served the hour-old page.
     */
    public function test_a_newly_generated_notification_orphans_the_cached_feed(): void
    {
        $this->getJson('/api/accountant/notifications')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // The real writer, resolved from the container exactly as the movement service
        // gets it — a raw insert would prove nothing about the counter.
        $this->notificationThroughTheWriter();

        $this->getJson('/api/accountant/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'low_stock');
    }

    public function test_an_account_with_no_employee_record_cannot_read_the_feed(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/notifications')
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');
    }

    public function test_the_feed_refuses_an_unauthenticated_caller(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/accountant/notifications')->assertStatus(401);
    }

    // ---- GET /accountant/tasks ---------------------------------------------------------

    public function test_the_task_list_answers_with_the_envelope_and_the_branchs_tasks(): void
    {
        $this->getJson('/api/accountant/tasks')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Tasks retrieved successfully.')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->ownTask->id)
            ->assertJsonPath('data.0.branch_id', $this->damascus->id)
            ->assertJsonPath('data.0.title', 'Reconcile the branch cash drawer')
            ->assertJsonPath('data.0.priority', 'high')
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.completed_at', null)
            ->assertJsonPath('pagination.total_items', 1);
    }

    /**
     * `users` has NO `name` column — first/middle/last only — and this project has already
     * shipped nulls from reading `->name`. The role comes from `roles` through
     * `role_user`, reported as the table spells it.
     */
    public function test_the_sender_is_named_and_carries_the_role_from_role_user(): void
    {
        $this->getJson('/api/accountant/tasks')
            ->assertOk()
            ->assertJsonPath('data.0.sender_employee_id', $this->sender->id)
            ->assertJsonPath('data.0.sender_name', 'Nour Adnan Sabbagh')
            ->assertJsonPath('data.0.sender_role', 'Teacher')
            ->assertJsonPath('data.0.assignee_employee_id', $this->employee->id);
    }

    /**
     * The sender's employee row carries BelongsToBranch, so a task raised from head office
     * would have its sender nulled by the global scope and the name would go missing —
     * the exact failure AuditLogResource avoids by not loading the relation at all.
     */
    public function test_a_sender_from_another_branch_is_still_named(): void
    {
        $hqUser = User::factory()->create([
            'first_name' => 'Maha', 'middle_name' => 'Rifaat', 'last_name' => 'Darwish',
        ]);
        $hq = Employee::factory()->create(['user_id' => $hqUser->id, 'branch_id' => $this->aleppo->id]);

        $task = $this->task($this->damascus, 'Head office: file the quarterly return');
        $task->update(['sender_employee_id' => $hq->id]);

        $this->getJson('/api/accountant/tasks')
            ->assertOk()
            ->assertJsonPath('data.0.id', $task->id)
            ->assertJsonPath('data.0.sender_name', 'Maha Rifaat Darwish');
    }

    public function test_the_task_list_can_be_narrowed_to_one_status(): void
    {
        $done = $this->task($this->damascus, 'Submit the payroll sheet', TaskStatus::COMPLETED);

        $this->getJson('/api/accountant/tasks?status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $done->id);

        $this->getJson('/api/accountant/tasks?status=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->ownTask->id);
    }

    /**
     * The filter reaches the cache key raw, so its alphabet has to be finite — and an
     * unrecognised status answering with an empty page reads as "you have no tasks"
     * rather than "there is no such status".
     */
    public function test_an_unknown_status_filter_is_refused_by_the_form_request(): void
    {
        $this->getJson('/api/accountant/tasks?status=archived')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    /** Spec §6 case 10 for the task key. */
    public function test_each_branch_reads_its_own_tasks_and_never_the_others_cached_page(): void
    {
        $this->getJson('/api/accountant/tasks')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->ownTask->id);

        Sanctum::actingAs($this->accountantAt($this->aleppo));

        $this->getJson('/api/accountant/tasks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->foreignTask->id);
    }

    public function test_an_account_with_no_employee_record_cannot_read_the_tasks(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/tasks')
            ->assertStatus(403)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');
    }

    // ---- PUT /accountant/tasks/{id}/status ---------------------------------------------

    public function test_a_task_is_moved_along_its_statuses(): void
    {
        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Task status updated successfully.')
            ->assertJsonPath('data.id', $this->ownTask->id)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.sender_name', 'Nour Adnan Sabbagh')
            // Not completed, so nothing is stamped.
            ->assertJsonPath('data.completed_at', null);

        $this->assertSame(TaskStatus::IN_PROGRESS, $this->ownTask->fresh()->status);
        $this->assertNull($this->ownTask->fresh()->completed_at);
    }

    public function test_completing_a_task_stamps_completed_at(): void
    {
        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $completedAt = $this->ownTask->fresh()->completed_at;

        $this->assertNotNull($completedAt);

        // Re-sending the same status does not restate when the work was finished.
        $this->travel(1)->minutes();
        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'completed'])->assertOk();

        $this->assertSame(
            $completedAt->toDateTimeString(),
            $this->ownTask->fresh()->completed_at->toDateTimeString()
        );
    }

    public function test_reopening_a_task_clears_completed_at(): void
    {
        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'completed'])
            ->assertOk();

        $this->assertNotNull($this->ownTask->fresh()->completed_at);

        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.completed_at', null);

        // The column names the status it accompanies. A row reading `in_progress` while
        // carrying a completion date states two contradictory things at once.
        $this->assertNull($this->ownTask->fresh()->completed_at);
    }

    /**
     * **Spec §6 case 8**, both halves: the code AND nothing written. A branch check that
     * arrives after the save answers 403 over a row it has already changed — Phase 1
     * shipped exactly that in close().
     */
    public function test_a_task_at_another_branch_is_refused_with_403_and_nothing_is_written(): void
    {
        $before = $this->foreignTask->fresh();

        $this->putJson("/api/accountant/tasks/{$this->foreignTask->id}/status", ['status' => 'completed'])
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Unauthorized. You may only update a task at your own branch.');

        $after = $this->foreignTask->fresh();

        $this->assertSame(TaskStatus::PENDING, $after->status);
        $this->assertNull($after->completed_at);
        $this->assertSame($before->updated_at->toDateTimeString(), $after->updated_at->toDateTimeString());
    }

    public function test_an_unknown_task_is_a_404(): void
    {
        $this->putJson('/api/accountant/tasks/999999/status', ['status' => 'completed'])
            ->assertStatus(404);
    }

    public function test_an_unknown_status_is_refused_by_the_form_request(): void
    {
        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'archived'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->assertSame(TaskStatus::PENDING, $this->ownTask->fresh()->status);
    }

    /** One tick moves the row between two cached pages, so the hour-long page has to go. */
    public function test_moving_a_task_orphans_the_cached_task_list(): void
    {
        $this->getJson('/api/accountant/tasks')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'pending');

        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'completed'])
            ->assertOk();

        $this->getJson('/api/accountant/tasks')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'completed');
    }

    public function test_an_account_with_no_employee_record_cannot_move_a_task(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson("/api/accountant/tasks/{$this->ownTask->id}/status", ['status' => 'completed'])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');

        $this->assertSame(TaskStatus::PENDING, $this->ownTask->fresh()->status);
    }

    // ---- helpers -----------------------------------------------------------------------

    private function accountantAt(Branch $branch): User
    {
        $user = User::factory()->create();
        Employee::factory()->create(['user_id' => $user->id, 'branch_id' => $branch->id]);

        return $user;
    }

    /** A notification written the way the API really writes one. */
    private function notificationThroughTheWriter(): void
    {
        $item = InventoryItem::create([
            'code' => 'MN-BK-909', 'title' => 'Headway Elementary',
            'category' => 'كتب دراسية', 'unit_cost_usd' => 6.5, 'unit_price_usd' => 9,
        ]);

        $stock = InventoryStock::create([
            'inventory_item_id' => $item->id,
            'branch_id' => $this->damascus->id,
            'quantity' => 1,
            'min_quantity' => 5,
        ]);

        app(StaffNotifier::class)->lowStock($stock);
    }
}
