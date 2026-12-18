<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DepartmentPositionCsvTransferTest extends TestCase
{
    use RefreshDatabase;

    private const DEPARTMENT_HEADERS = ['name', 'code', 'description', 'is_active'];

    private const POSITION_HEADERS = ['name', 'department', 'description', 'base_salary', 'is_active'];

    public function test_hr_admin_can_export_and_import_department_csv(): void
    {
        $hrAdmin = $this->userWithRole('HR Admin');
        Department::create(['name' => 'Existing Department', 'code' => 'EXIST']);

        $this->actingAs($hrAdmin)
            ->get(route('admin.departments.index'))
            ->assertOk()
            ->assertSee('Export CSV')
            ->assertSee('Import departments from CSV')
            ->assertSee(implode(', ', self::DEPARTMENT_HEADERS));

        $export = $this->actingAs($hrAdmin)
            ->get(route('admin.departments.export'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('name,code,description,is_active', $export->streamedContent());
        $this->assertStringContainsString('"Existing Department",EXIST', $export->streamedContent());

        $csv = $this->makeCsv([
            ['New Department', 'NEW', 'Created from CSV', '0'],
            ['Existing Department', 'DUPLICATE', 'Do not replace', '1'],
            ['Invalid Department', '', '', 'enabled'],
        ], self::DEPARTMENT_HEADERS);

        $this->actingAs($hrAdmin)
            ->post(route('admin.departments.import'), [
                'file' => UploadedFile::fake()->createWithContent('departments.csv', $csv),
            ])
            ->assertRedirect(route('admin.departments.index'))
            ->assertSessionHas('department_import_result', function (array $result): bool {
                return $result['imported'] === 1
                    && $result['skipped'] === 2
                    && count($result['errors']) === 2;
            });

        $this->assertDatabaseHas('departments', [
            'name' => 'New Department',
            'code' => 'NEW',
            'description' => 'Created from CSV',
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('departments', [
            'name' => 'Existing Department',
            'code' => 'EXIST',
        ]);
    }

    public function test_hr_admin_can_export_and_import_positions_using_department_names(): void
    {
        $hrAdmin = $this->userWithRole('HR Admin');
        $department = Department::create(['name' => 'Operations']);
        Position::create([
            'name' => 'Existing Position',
            'department_id' => $department->id,
        ]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.positions.index'))
            ->assertOk()
            ->assertSee('Export CSV')
            ->assertSee('Import positions from CSV')
            ->assertSee(implode(', ', self::POSITION_HEADERS));

        $export = $this->actingAs($hrAdmin)
            ->get(route('admin.positions.export'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('name,department,description,base_salary,is_active', $export->streamedContent());
        $this->assertStringContainsString('"Existing Position",Operations', $export->streamedContent());

        $csv = $this->makeCsv([
            ['New Position', 'Operations', 'Created from CSV', '42500.50', '0'],
            ['Existing Position', 'Operations', 'Do not replace', '', '1'],
            ['Missing Department Position', 'Not a department', '', '', '1'],
        ], self::POSITION_HEADERS);

        $this->actingAs($hrAdmin)
            ->post(route('admin.positions.import'), [
                'file' => UploadedFile::fake()->createWithContent('positions.csv', $csv),
            ])
            ->assertRedirect(route('admin.positions.index'))
            ->assertSessionHas('position_import_result', function (array $result): bool {
                return $result['imported'] === 1
                    && $result['skipped'] === 2
                    && count($result['errors']) === 2;
            });

        $this->assertDatabaseHas('positions', [
            'name' => 'New Position',
            'department_id' => $department->id,
            'description' => 'Created from CSV',
            'base_salary' => '42500.50',
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('positions', [
            'name' => 'Existing Position',
            'department_id' => $department->id,
        ]);
        $this->assertDatabaseMissing('positions', ['name' => 'Missing Department Position']);
    }

    public function test_catalog_csv_import_requires_all_exported_headers(): void
    {
        $hrAdmin = $this->userWithRole('HR Admin');
        $csv = $this->makeCsv([], ['name', 'code', 'description']);

        $this->actingAs($hrAdmin)
            ->post(route('admin.departments.import'), [
                'file' => UploadedFile::fake()->createWithContent('departments.csv', $csv),
            ])
            ->assertSessionHasErrors('file');
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::create(['name' => $roleName, 'permissions' => []]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function makeCsv(array $rows, array $headers): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $headers, ',', '"', '\\');

        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '\\');
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }
}
