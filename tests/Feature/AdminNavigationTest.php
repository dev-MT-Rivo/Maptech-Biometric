<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_admin_navigation_shows_the_dtr_link_once(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $response = $this->actingAs($user)
            ->get(route('admin.employees.index'))
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertSee('Biometrics Logs')
            ->assertDontSee('Biometric Devices');

        $this->assertSame(
            1,
            substr_count($response->getContent(), '<span class="nav-text">HR Admin DTR</span>')
        );
    }

    public function test_hr_admin_can_access_the_dashboard(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Total Users');
    }
}
