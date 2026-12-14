@extends('layouts.app')

@section('title', "Inactive Employees - Maptech's Employee System")

@section('content')
<div class="content-wrapper employees-index-page">
    <div class="row mb-4 align-items-center">
        <div class="col-md-6">
            <h1 class="h3"><i class="fas fa-user-slash"></i> Inactive Employees</h1>
        </div>
        <div class="col-md-6 text-end">
            <a href="{{ route('admin.employees.index') }}" class="btn btn-light">
                <i class="fas fa-arrow-left me-1"></i> Back to employees
            </a>
        </div>
    </div>

    <div class="alert alert-info" role="status">
        Inactive profiles and their login accounts are retained. Reactivating an employee restores access to their account.
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover mb-0 employees-index-table">
                <thead class="table-light">
                    <tr>
                        <th>Employee ID</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Department</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($employees as $employee)
                        <tr>
                            <td class="fw-bold">{{ $employee->employee_id }}</td>
                            <td>{{ $employee->full_name }}</td>
                            <td>{{ $employee->email }}</td>
                            <td>{{ $employee->department?->name ?? '-' }}</td>
                            <td><span class="badge bg-secondary">Inactive</span></td>
                            <td>
                                <form method="POST" action="{{ route('admin.employees.activate', $employee->id) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="btn btn-sm btn-success">
                                        <i class="fas fa-user-check me-1"></i> Reactivate
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">There are no inactive employees.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="d-flex justify-content-center mt-4">{{ $employees->links() }}</div>
</div>
@endsection
