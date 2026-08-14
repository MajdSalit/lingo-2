<?php

namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Student;
use App\Models\StudentAlert;
use App\Models\User;
use App\Services\Student\StudentNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StudentNotificationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_alerts_are_returned_newest_first_for_that_student_only(): void
    {
        $branch = Branch::factory()->create();
        $mine = Student::factory()->create();
        $other = Student::factory()->create();

        // created_at is not fillable, so it has to be set after the insert.
        $older = StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $mine->id, 'branch_id' => $branch->id, 'alert' => 'Older',
        ]);
        $older->forceFill(['created_at' => now()->subDay()])->save();

        StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $mine->id, 'branch_id' => $branch->id, 'alert' => 'Newer',
        ]);
        StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $other->id, 'branch_id' => $branch->id, 'alert' => 'Not mine',
        ]);

        $alerts = (new StudentNotificationService)->getNotifications($mine->id);

        $this->assertCount(2, $alerts);
        $this->assertSame('Newer', $alerts->first()->alert);
    }

    /** `users` has no fcm_token column, so the value is logged and discarded. */
    public function test_the_fcm_token_is_logged_rather_than_stored(): void
    {
        Log::shouldReceive('info')->once()->withArgs(
            fn (string $message) => str_contains($message, 'FCM token')
        );

        (new StudentNotificationService)->storeFcmToken(User::factory()->create()->id, 'abc123');

        $this->addToAssertionCount(1);
    }
}
