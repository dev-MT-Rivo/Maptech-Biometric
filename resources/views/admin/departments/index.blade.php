@extends('layouts.app')

@section('title', "Departments - Maptech's Employee System")

@section('content')
<div class="content-wrapper">
    <div class="row mb-4">
        <div class="col-md-6">
            <h1 class="h3"><i class="fas fa-building"></i> Departments</h1>
        </div>
        <div class="col-md-6 text-end d-flex flex-wrap justify-content-end gap-2">
            <a href="{{ route('admin.departments.export') }}" class="btn btn-outline-success">
                <i class="fas fa-file-csv"></i> Export CSV
            </a>
            <a href="{{ route('admin.departments.create') }}" class="btn btn-primary">
                <i class="fas fa-plus"></i> Add New Department
            </a>
        </div>
    </div>

    @if($errors->has('file'))
        <div class="alert alert-danger" role="alert">{{ $errors->first('file') }}</div>
    @endif

    @if(session('department_import_result'))
        @php($importResult = session('department_import_result'))
        <div class="alert {{ $importResult['skipped'] > 0 ? 'alert-warning' : 'alert-success' }}" role="status">
            <strong>Department import complete:</strong>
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
                    <h2 class="h6 mb-1">Import departments from CSV</h2>
                    <p class="text-muted small mb-0">
                        CSV columns (all required):
                        <span class="font-monospace text-break">{{ implode(', ', $departmentCsvHeaders) }}</span>.
                        Existing department names and codes are skipped.
                    </p>
                </div>
                <div class="col-lg-5">
                    <form method="POST" action="{{ route('admin.departments.import') }}" enctype="multipart/form-data" class="d-flex gap-2">
                        @csrf
                        <label class="visually-hidden" for="department-csv-file">Department CSV file</label>
                        <input id="department-csv-file" type="file" name="file" class="form-control" accept=".csv,text/csv" required>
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
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Name</th>
                        <th>Status</th>
                        <th>Employees</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($departments as $department)
                    <tr>
                        <td><strong>{{ $department->name }}</strong></td>
                        <td>
                            <span class="badge {{ $department->is_active ? 'bg-success' : 'bg-secondary' }}">
                                {{ $department->is_active ? 'Active' : 'Inactive' }}
                            </span>
                        </td>
                        <td><span class="badge bg-info">{{ $department->employees()->count() }}</span></td>
                        <td>
                            <a href="{{ route('admin.departments.show', $department) }}" class="btn btn-sm btn-info"><i class="fas fa-eye"></i></a>
                            <a href="{{ route('admin.departments.edit', $department) }}" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i></a>
                            <form method="POST" action="{{ route('admin.departments.destroy', $department) }}" class="d-inline" onsubmit="return confirm('Are you sure?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-danger"><i class="fas fa-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="4" class="text-center text-muted py-3">No departments found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="d-flex justify-content-center mt-4">
        {{ $departments->links() }}
    </div>
</div>
@endsection