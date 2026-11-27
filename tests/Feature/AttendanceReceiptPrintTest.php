<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceReceiptPrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_employee_receipt_print_layout_fits_the_table_to_landscape_page(): void
    {
        $role = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)
            ->get(route('admin.attendance.receipt', [
                'scope' => 'all',
                'date_from' => '2026-10-12',
                'date_to' => '2026-10-12',
            ]))
            ->assertOk()
            ->assertSee('size: A4 landscape;', false)
            ->assertSee('table-layout: fixed !important;', false)
            ->assertSee('overflow: visible !important;', false)
            ->assertSee('<colgroup>', false);
    }
}
