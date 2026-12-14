<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\EmployeeStatus;
use App\Models\EmploymentType;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeeCsvTransferTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = [
        'employee_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'date_of_birth',
        'gender',
        'address',
        'department',
        'position',
        'joining_date',
        'employment_type',
        'employee_status',
        'employment_status',
        'biometric_id',
        'device_name',
        'monthly_salary',
        'is_active',
    ];

    public function test_hr_admin_can_export_and_import_employees_while_skipping_existing_ids(): void
    {
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $employeeRole = Role::create(['name' => 'Employee', 'permissions' => []]);
        $hrAdmin = User::factory()->create(['role_id' => $hrRole->id]);
        $department = Department::create(['name' => 'Operations']);
        $position = Position::create([
            'name' => 'Coordinator',
            'department_id' => $department->id,
        ]);
        $employmentType = EmploymentType::create(['name' => 'Full-time']);
        $employeeStatus = EmployeeStatus::create(['name' => 'Regular']);
        $existingUser = User::factory()->create(['email' => 'existing@maptechisi.com']);
        Employee::create([
            'user_id' => $existingUser->id,
            'employee_id' => 'EMP-EXISTING',
            'first_name' => 'Existing',
            'last_name' => 'Employee',
            'email' => $existingUser->email,
            'joining_date' => '2025-01-01',
        ]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.employees.index'))
            ->assertOk()
            ->assertSee('Export CSV')
            ->assertSee('Import employees from CSV')
            ->assertSee(implode(', ', self::HEADERS))
            ->assertSee('Existing employee IDs are skipped.');

        $export = $this->actingAs($hrAdmin)
            ->get(route('admin.employees.export'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('employee_id,first_name,last_name,email', $export->streamedContent());
        $this->assertStringContainsString('EMP-EXISTING,Existing,Employee,existing@maptechisi.com', $export->streamedContent());

        $csv = $this->makeCsv([
            [
                'employee_id' => 'EMP-CSV-NEW',
                'first_name' => 'Jamie',
                'last_name' => 'Rivera',
                'email' => 'jamie.rivera@maptechisi.com',
                'phone' => '09171234567',
                'date_of_birth' => '1990-05-10',
                'gender' => 'Female',
                'address' => 'Unit 5, Main Road',
                'department' => 'Operations',
                'position' => 'Coordinator',
                'joining_date' => '2026-03-01',
                'employment_type' => 'Full-time',
                'employee_status' => 'Regular',
                'employment_status' => 'Active',
                'biometric_id' => 'BIO-CSV-NEW',
                'device_name' => 'Front desk terminal',
                'monthly_salary' => '50000.00',
                'is_active' => '1',
            ],
            [
                'employee_id' => 'EMP-EXISTING',
                'first_name' => 'Do Not',
                'last_name' => 'Overwrite',
                'email' => 'existing@maptechisi.com',
                'joining_date' => '2026-03-01',
            ],
            [
                'employee_id' => 'EMP-CSV-NO-BIO',
                'first_name' => 'Missing',
                'last_name' => 'Biometric',
                'email' => 'missing.biometric@maptechisi.com',
                'joining_date' => '2026-03-01',
            ],
        ]);

        $this->actingAs($hrAdmin)
            ->post(route('admin.employees.import'), [
                'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
            ])
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('employee_import_result', function (array $result): bool {
                return $result['imported'] === 1
                    && $result['skipped'] === 2
                    && count($result['errors']) === 2
                    && str_contains(implode(' ', $result['errors']), 'biometric id field is required');
            });

        $this->actingAs($hrAdmin)
            ->get(route('admin.employees.index'))
            ->assertOk()
            ->assertSee('1 imported, 2 skipped.')
            ->assertSee('Employee ID already exists; row skipped.');

        $employee = Employee::query()->where('employee_id', 'EMP-CSV-NEW')->firstOrFail();
        $login = User::query()->findOrFail($employee->user_id);

        $this->assertSame('Jamie', $employee->first_name);
        $this->assertSame('Unit 5, Main Road', $employee->address);
        $this->assertSame($department->id, $employee->department_id);
        $this->assertSame($position->id, $employee->position_id);
        $this->assertSame($employmentType->id, $employee->employment_type_id);
        $this->assertSame($employeeStatus->id, $employee->employee_status_id);
        $this->assertSame($employeeRole->id, $login->role_id);
        $this->assertTrue($login->must_change_password);
        $this->assertTrue(Hash::check('password', $login->password));
        $this->assertDatabaseHas('employee_devices', [
            'employee_id' => $employee->id,
            'device_identifier' => 'BIO-CSV-NEW',
            'device_name' => 'Front desk terminal',
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('employees', [
            'employee_id' => 'EMP-EXISTING',
            'first_name' => 'Existing',
        ]);
        $this->assertDatabaseMissing('employees', ['employee_id' => 'EMP-CSV-NO-BIO']);
    }

    public function test_super_admin_can_import_and_export_employee_csv(): void
    {
        $adminRole = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        Role::create(['name' => 'Employee', 'permissions' => []]);
        $admin = User::factory()->create(['role_id' => $adminRole->id]);
        $csv = $this->makeCsv([[
            'employee_id' => 'EMP-ADMIN-CSV',
            'first_name' => 'Admin',
            'last_name' => 'Import',
            'email' => 'admin.import@maptechisi.com',
            'joining_date' => '2026-03-01',
            'biometric_id' => 'BIO-ADMIN-CSV',
        ]]);

        $this->actingAs($admin)
            ->post(route('admin.employees.import'), [
                'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
            ])
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('employee_import_result.imported', 1);

        $this->actingAs($admin)
            ->get(route('admin.employees.export'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->assertDatabaseHas('employees', ['employee_id' => 'EMP-ADMIN-CSV']);
    }

    public function test_employee_import_requires_every_exported_csv_header(): void
    {
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $hrAdmin = User::factory()->create(['role_id' => $hrRole->id]);
        $headers = array_values(array_diff(self::HEADERS, ['device_name']));

        $this->actingAs($hrAdmin)
            ->post(route('admin.employees.import'), [
                'file' => UploadedFile::fake()->createWithContent('employees.csv', $this->makeCsv([], $headers)),
            ])
            ->assertSessionHasErrors('file');
    }

    public function test_importing_an_inactive_employee_disables_the_login_account(): void
    {
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        Role::create(['name' => 'Employee', 'permissions' => []]);
        $hrAdmin = User::factory()->create(['role_id' => $hrRole->id]);
        $csv = $this->makeCsv([[
            'employee_id' => 'EMP-CSV-INACTIVE',
            'first_name' => 'Inactive',
            'last_name' => 'Import',
            'email' => 'inactive.import@maptechisi.com',
            'joining_date' => '2026-03-01',
            'biometric_id' => 'BIO-CSV-INACTIVE',
            'is_active' => '0',
        ]]);

        $this->actingAs($hrAdmin)
            ->post(route('admin.employees.import'), [
                'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
            ])
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('employee_import_result.imported', 1);

        $employee = Employee::withTrashed()->where('employee_id', 'EMP-CSV-INACTIVE')->firstOrFail();
        $this->assertFalse($employee->is_active);
        $this->assertFalse($employee->user->is_active);
    }

    private function makeCsv(array $rows, array $headers = self::HEADERS): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $headers, ',', '"', '\\');

        foreach ($rows as $row) {
            $values = array_map(fn ($header) => $row[$header] ?? '', $headers);
            fputcsv($stream, $values, ',', '"', '\\');
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }
}
