<?php

namespace Tests\Feature;

use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AdminReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_users_cannot_view_the_admin_report(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.report'))->assertForbidden();
    }

    public function test_admin_report_shows_user_charges_profit_and_exact_provider_reconciliation(): void
    {
        Cache::forget('pixelforge.usage.'.hash('sha256', now('UTC')->toDateString().'|'.now('UTC')->toDateString()));
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $user = User::factory()->create(['name' => 'Image Customer', 'email' => 'customer@example.com']);
        $completedAt = now('UTC')->setTime(10, 0);
        $date = $completedAt->toDateString();
        $this->createSucceededGeneration($user, $completedAt);
        Http::fake([
            '*usage*' => Http::response([
                'data' => [[
                    'date' => $date,
                    'cost_usd' => '0.000055000',
                ]],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.report', ['start_date' => $date, 'end_date' => $date]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/Report')
                ->where('totals.user_charges', '0.0000687500')
                ->where('totals.provider_costs', '0.0000550000')
                ->where('totals.profit', '0.0000137500')
                ->where('reportRows.data.0.user_email', 'customer@example.com')
                ->where('reportRows.data.0.profit', '0.0000137500')
                ->where('reconciliation.available', true)
                ->where('reconciliation.days.0.difference', '0.0000000000'));
    }

    public function test_admin_access_can_be_granted_and_revoked_from_the_console(): void
    {
        $user = User::factory()->create();

        Artisan::call('users:admin', ['email' => $user->email, 'access' => 'grant']);
        $this->assertTrue($user->fresh()->is_admin);

        Artisan::call('users:admin', ['email' => $user->email, 'access' => 'revoke']);
        $this->assertFalse($user->fresh()->is_admin);
    }

    private function createSucceededGeneration(User $user, mixed $completedAt): Generation
    {
        return Generation::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'idempotency_key' => (string) Str::uuid(),
            'pixelforge_id' => 'gen_report123',
            'submission_state' => 'accepted',
            'provider_status' => 'succeeded',
            'submission_attempts' => 1,
            'prompt' => 'A completed billed image',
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
            'actual_provider_cost' => '0.000055000',
            'actual_user_charge' => '0.0000687500',
            'completed_at' => $completedAt,
        ]);
    }
}
