@extends('layouts.app')

@section('title', "Employees - Maptech's Employee System")

@section('content')
<div class="content-wrapper employees-index-page">
    <div class="row mb-4">
        <div class="col-md-6"><h1 class="h3"><i class="fas fa-users"></i> Employees</h1></div>
        <div class="col-md-6 text-end d-flex flex-wrap justify-content-end gap-2">
            <a href="{{ route('admin.employee-devices.index') }}" class="btn btn-light">
                <i class="fas fa-fingerprint"></i> Device users
                @if($pendingDeviceUserCount)
                <span class="badge bg-warning text-dark ms-1">{{ $pendingDeviceUserCount }} pending</span>
                @endif
            </a>
            <a href="{{ route('admin.employees.inactive') }}" class="btn btn-outline-secondary">
                <i class="fas fa-user-slash"></i> Inactive employees
                @if($inactiveEmployeeCount)
                    <span class="badge bg-secondary ms-1">{{ $inactiveEmployeeCount }}</span>
                @endif
            </a>
            <a href="{{ route('admin.employees.export') }}" class="btn btn-outline-success">
                <i class="fas fa-file-csv"></i> Export CSV
            </a>
            <a href="{{ route('admin.employees.create') }}" class="btn btn-primary"><i class="fas fa-plus"></i> Add New Employee</a>
        </div>
    </div>

    @if(session('employee_import_result'))
        @php($importResult = session('employee_import_result'))
        <div class="alert {{ $importResult['skipped'] > 0 ? 'alert-warning' : 'alert-success' }}" role="status">
            <strong>Employee import complete:</strong>
            {{ $importResult['imported'] }} imported, {{ $importResult['skipped'] }} skipped.
            @if($importResult['errors'])
                <ul class="mb-0 mt-2">
                    @foreach($importResult['errors'] as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
            @if($importResult['omitted_errors'] > 0)
                <div class="small mt-2">{{ $importResult['omitted_errors'] }} additional row error(s) not shown.</div>
            @endif
        </div>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <div class="row align-items-end g-3">
                <div class="col-lg-7">
                    <h2 class="h6 mb-1">Import employees from CSV</h2>
                    <p class="text-muted small mb-0">
                        CSV columns (all required, in order):
                        <span class="font-monospace text-break">{{ implode(', ', $employeeCsvHeaders) }}</span>.
                        Every row must include a biometric_id; other optional profile values may be blank.
                        Dates use YYYY-MM-DD and related names must match existing records. Existing employee IDs are skipped.
                        New login accounts use the temporary password <strong>password</strong> and must change it at first login.
                    </p>
                </div>
                <div class="col-lg-5">
                    <form method="POST" action="{{ route('admin.employees.import') }}" enctype="multipart/form-data" class="d-flex gap-2">
                        @csrf
                        <label class="visually-hidden" for="employee-csv-file">Employee CSV file</label>
                        <input id="employee-csv-file" type="file" name="file" class="form-control" accept=".csv,text/csv" required>
                        <button type="submit" class="btn btn-outline-primary flex-shrink-0">
                            <i class="fas fa-upload me-1"></i> Import CSV
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover mb-0 employees-index-table">
                <thead class="table-light">
                    <tr>
                        <th>Employee ID</th>
                        <th>Name</th>
                        <th>Department</th>
                        <th>Position</th>
                        <th>Device users</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($employees as $employee)
                    <tr>
                        <td class="employee-id-cell fw-bold">{{ $employee->employee_id }}</td>
                        <td class="employee-name-cell"><strong>{{ $employee->full_name }}</strong></td>
                        <td>{{ $employee->department?->name ?? '-' }}</td>
                        <td>{{ $employee->position?->name ?? '-' }}</td>
                        <td>
                            @forelse($employee->devices->take(2) as $device)
                            <div>
                                @if($device->device_user_name)<small class="d-block text-muted">{{ $device->device_user_name }}</small>@endif
                                <code>{{ $device->device_identifier }}</code>@if($device->is_primary) <span class="badge bg-success">Primary</span>@endif
                            </div>
                            @empty
                            <span class="text-muted">Not mapped</span>
                            @endforelse
                            @if($employee->devices->count() > 2)
                            <small class="text-muted">+{{ $employee->devices->count() - 2 }} more</small>
                            @endif
                        </td>
                        <td class="employee-status-cell"><span class="badge bg-success">{{ $employee->employment_status }}</span></td>
                        <td class="employee-actions-cell">
                            <a href="{{ route('admin.employees.show', $employee) }}" class="btn btn-sm btn-info"><i class="fas fa-eye"></i></a>
                            <a href="{{ route('admin.employees.edit', $employee) }}" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i></a>
                            <form method="POST" action="{{ route('admin.employees.deactivate', $employee->id) }}" class="d-inline" onsubmit="return confirm('Deactivate this employee? Their account will be disabled, and you can reactivate them later.')">
                                @csrf
                                @method('PATCH')
                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Deactivate employee"><i class="fas fa-user-slash"></i></button>
                            </form>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="text-center text-muted py-3">No employees found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="d-flex justify-content-center mt-4">{{ $employees->links() }}</div>
</div>
@endsection

@section('styles')
<style>
    .employees-index-table {
        min-width: 980px;
    }

    .employees-index-table thead th {
        white-space: nowrap;
        vertical-align: middle;
    }

    .employees-index-table tbody td {
        vertical-align: middle;
    }

    .employees-index-table .employee-id-cell,
    .employees-index-table .employee-status-cell,
    .employees-index-table .employee-actions-cell {
        white-space: nowrap;
    }

    .employees-index-table .employee-name-cell {
        min-width: 170px;
        line-height: 1.35;
    }

    .employees-index-table td code {
        white-space: nowrap;
    }

    .employees-index-table .employee-actions-cell {
        min-width: 132px;
    }

    .employees-index-table .employee-id-cell {
        min-width: 96px;
    }

    @media (max-width: 991.98px) {
        .employees-index-page .row.mb-4 {
            row-gap: 12px;
        }

        .employees-index-page .col-md-6.text-end {
            text-align: left !important;
            justify-content: flex-start !important;
        }
    }
</style>
@endsection
