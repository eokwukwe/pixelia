<?php

namespace Tests\Feature;

use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_users_only_see_their_own_generations(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $this->createGeneration($otherUser, 'Another user’s image');
        $this->createGeneration($user, 'My image');
        $this->actingAs($user);

        $this->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard')
                ->has('generations.data', 1)
                ->where('generations.data.0.prompt', 'My image'));
    }

    private function createGeneration(User $user, string $prompt): Generation
    {
        return Generation::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'idempotency_key' => (string) Str::uuid(),
            'submission_state' => 'pending',
            'submission_attempts' => 1,
            'prompt' => $prompt,
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'estimate_usage' => [],
            'estimate_rate_input_text' => '5.00',
            'estimate_rate_input_image' => '10.00',
            'estimate_rate_output' => '40.00',
            'estimate_rate_reasoning' => '12.50',
            'estimated_provider_cost_min' => '0.000001000',
            'estimated_provider_cost_max' => '0.001000000',
            'estimated_user_charge_min' => '0.0000012500',
            'estimated_user_charge_max' => '0.0012500000',
        ]);
    }
}
