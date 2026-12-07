<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LogoutRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_getting_logout_redirects_without_logging_the_user_out(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/logout')
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_posting_logout_logs_the_user_out(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect('/');

        $this->assertGuest();
    }
}
