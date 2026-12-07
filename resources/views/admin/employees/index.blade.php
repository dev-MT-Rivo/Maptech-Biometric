@extends('layouts.app')

@section('title', "Employees - Maptech's Employee System")

@section('content')
<div class="content-wrapper employees-index-page">
    <div class="row mb-4">
        <div class="col-md-6"><h1 class="h3"><i class="fas fa-users"></i> Employees</h1></div>
        <div class="col-md-6 text-end d-flex justify-content-end gap-2">
            <a href="{{ route('admin.employee-devices.index') }}" class="btn btn-light">
                <i class="fas fa-fingerprint"></i> Device users
                @if($pendingDeviceUserCount)
                <span class="badge bg-warning text-dark ms-1">{{ $pendingDeviceUserCount }} pending</span>
                @endif
            </a>
            <a href="{{ route('admin.employees.create') }}" class="btn btn-primary"><i class="fas fa-plus"></i> Add New Employee</a>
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
                        <td class="employee-status-cell"><span class="badge {{ $employee->is_active ? 'bg-success' : 'bg-secondary' }}">{{ $employee->employment_status }}</span></td>
                        <td class="employee-actions-cell">
                            <a href="{{ route('admin.employees.show', $employee) }}" class="btn btn-sm btn-info"><i class="fas fa-eye"></i></a>
                            <a href="{{ route('admin.employees.edit', $employee) }}" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i></a>
                            <form method="POST" action="{{ route('admin.employees.destroy', $employee) }}" class="d-inline" onsubmit="return confirm('Are you sure?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-danger"><i class="fas fa-trash"></i></button>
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
