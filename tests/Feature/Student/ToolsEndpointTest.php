<?php

namespace Tests\Feature\Student;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ToolsEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_tools_returns_the_stubbed_flashcard_and_an_empty_summary_list(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/tools')
            ->assertOk()
            ->assertJsonPath('data.active_flashcard.correct_answer', 'A')
            ->assertJsonCount(4, 'data.active_flashcard.options')
            ->assertJsonCount(0, 'data.class_summaries')
            ->assertJsonStructure(['data' => ['active_flashcard' => ['id', 'card_number',
                'total_cards', 'question', 'options', 'correct_answer', 'correct_answer_text'],
                'class_summaries']]);
    }

    public function test_tools_is_refused_for_a_non_student(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/tools')->assertStatus(403);
    }
}
