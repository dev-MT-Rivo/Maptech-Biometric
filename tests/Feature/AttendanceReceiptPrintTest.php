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

    public function test_hr_admin_receipt_back_link_returns_to_hr_attendance_report(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $dateFrom = '2026-10-12';
        $dateTo = '2026-10-15';

        $this->actingAs($user)
            ->get(route('admin.attendance.receipt', [
                'scope' => 'all',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]))
            ->assertOk()
            ->assertSee(route('admin.attendance.hr-admin', [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]));
    }
}
