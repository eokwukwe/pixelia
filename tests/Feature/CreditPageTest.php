<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class CreditPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_view_the_credit_page(): void
    {
        $this->get(route('credits.index'))->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_view_their_credit_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('credits.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Credits')
                ->where('credits.available', '0.0000000000')
                ->has('creditActivity.data', 0));
    }
}
