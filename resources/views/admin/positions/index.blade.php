@extends('layouts.app')

@section('title', "Positions - Maptech's Employee System")

@section('content')
<div class="content-wrapper">
    <div class="row mb-4">
        <div class="col-md-6"><h1 class="h3"><i class="fas fa-briefcase"></i> Positions</h1></div>
        <div class="col-md-6 text-end d-flex flex-wrap justify-content-end gap-2">
            <a href="{{ route('admin.positions.export') }}" class="btn btn-outline-success">
                <i class="fas fa-file-csv"></i> Export CSV
            </a>
            <a href="{{ route('admin.positions.create') }}" class="btn btn-primary"><i class="fas fa-plus"></i> Add New Position</a>
        </div>
    </div>

    @if($errors->has('file'))
        <div class="alert alert-danger" role="alert">{{ $errors->first('file') }}</div>
    @endif

    @if(session('position_import_result'))
        @php($importResult = session('position_import_result'))
        <div class="alert {{ $importResult['skipped'] > 0 ? 'alert-warning' : 'alert-success' }}" role="status">
            <strong>Position import complete:</strong>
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
                    <h2 class="h6 mb-1">Import positions from CSV</h2>
                    <p class="text-muted small mb-0">
                        CSV columns (all required):
                        <span class="font-monospace text-break">{{ implode(', ', $positionCsvHeaders) }}</span>.
                        The department column must match an existing department name. Existing position names are skipped.
                    </p>
                </div>
                <div class="col-lg-5">
                    <form method="POST" action="{{ route('admin.positions.import') }}" enctype="multipart/form-data" class="d-flex gap-2">
                        @csrf
                        <label class="visually-hidden" for="position-csv-file">Position CSV file</label>
                        <input id="position-csv-file" type="file" name="file" class="form-control" accept=".csv,text/csv" required>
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
                        <th>Department</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($positions as $position)
                    <tr>
                        <td><strong>{{ $position->name }}</strong></td>
                        <td>{{ $position->department?->name ?? '-' }}</td>
                        <td><span class="badge {{ $position->is_active ? 'bg-success' : 'bg-secondary' }}">{{ $position->is_active ? 'Active' : 'Inactive' }}</span></td>
                        <td>
                            <a href="{{ route('admin.positions.show', $position) }}" class="btn btn-sm btn-info"><i class="fas fa-eye"></i></a>
                            <a href="{{ route('admin.positions.edit', $position) }}" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i></a>
                            <form method="POST" action="{{ route('admin.positions.destroy', $position) }}" class="d-inline" onsubmit="return confirm('Are you sure?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-danger"><i class="fas fa-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="4" class="text-center text-muted py-3">No positions found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="d-flex justify-content-center mt-4">{{ $positions->links() }}</div>
</div>
@endsection