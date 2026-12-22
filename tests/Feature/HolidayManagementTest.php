<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HolidayManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_admin_can_manage_holidays_and_select_the_holiday_type(): void
    {
        $user = $this->userWithRole('HR Admin');

        $this->actingAs($user)
            ->get(route('admin.holidays.index'))
            ->assertOk()
            ->assertSee('Holidays');
        $this->get(route('admin.holidays.create'))->assertOk()->assertSee('Holiday Type');

        $this->post(route('admin.holidays.store'), [
            'name' => 'Founding Day',
            'date' => '2027-04-15',
            'type' => Holiday::TYPE_REGULAR,
            'description' => 'Annual city holiday.',
        ])->assertRedirect(route('admin.holidays.index'));

        $holiday = Holiday::query()->firstOrFail();
        $this->assertSame('Founding Day', $holiday->name);
        $this->assertSame('regular', $holiday->type);
        $this->assertSame('Annual city holiday.', $holiday->description);

        $this->get(route('admin.holidays.index'))
            ->assertOk()
            ->assertSee('Regular Holiday')
            ->assertSee('Founding Day');

        $this->put(route('admin.holidays.update', $holiday), [
            'name' => 'Founding Day Observed',
            'date' => '2027-04-16',
            'type' => Holiday::TYPE_SPECIAL_NON_WORKING,
            'description' => '',
        ])->assertRedirect(route('admin.holidays.index'));

        $this->assertDatabaseHas('holidays', [
            'id' => $holiday->id,
            'name' => 'Founding Day Observed',
            'type' => Holiday::TYPE_SPECIAL_NON_WORKING,
            'description' => null,
        ]);
        $this->assertSame('2027-04-16', $holiday->fresh()->date->format('Y-m-d'));
        $this->get(route('admin.holidays.edit', $holiday))
            ->assertOk()
            ->assertSee('Special Non-Working Holiday');
        $this->get(route('admin.holidays.index'))
            ->assertOk()
            ->assertSee('Special Non-Working Holiday');

        $this->delete(route('admin.holidays.destroy', $holiday))
            ->assertRedirect(route('admin.holidays.index'));

        $this->assertDatabaseMissing('holidays', ['id' => $holiday->id]);
    }

    public function test_super_admin_can_access_holiday_management_but_employee_cannot(): void
    {
        $superAdmin = $this->userWithRole('Super Admin');
        $this->actingAs($superAdmin)->get(route('admin.holidays.index'))->assertOk();

        $employee = $this->userWithRole('Employee');
        $this->actingAs($employee)->get(route('admin.holidays.index'))->assertForbidden();
    }

    public function test_holiday_type_must_be_one_of_the_supported_types(): void
    {
        $user = $this->userWithRole('HR Admin');

        $this->actingAs($user)
            ->from(route('admin.holidays.create'))
            ->post(route('admin.holidays.store'), [
                'name' => 'Invalid Holiday',
                'date' => '2027-04-15',
                'type' => 'optional_holiday',
            ])
            ->assertSessionHasErrors('type');

        $this->assertDatabaseCount('holidays', 0);
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::create(['name' => $roleName, 'permissions' => []]);

        return User::factory()->create(['role_id' => $role->id]);
    }
}
