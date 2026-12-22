@extends('layouts.app')

@section('title', 'Holidays')

@section('content')
<div class="content-wrapper">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h3 mb-0">Holidays</h1>
        <a href="{{ route('admin.holidays.create') }}" class="btn btn-primary">Add Holiday</a>
    </div>

    <div class="card p-3">
        <div class="table-responsive">
            <table class="table table-striped align-middle mb-0">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Holiday</th>
                        <th>Type</th>
                        <th>Description</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($holidays as $holiday)
                        <tr>
                            <td>{{ $holiday->date->format('M d, Y') }}</td>
                            <td>{{ $holiday->name }}</td>
                            <td>{{ $holiday->type_label }}</td>
                            <td>{{ $holiday->description ?: '—' }}</td>
                            <td class="text-end text-nowrap">
                                <a href="{{ route('admin.holidays.edit', $holiday) }}" class="btn btn-sm btn-warning">Edit</a>
                                <form action="{{ route('admin.holidays.destroy', $holiday) }}" method="POST" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('Delete this holiday?')">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">No holidays have been added.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $holidays->links() }}</div>
    </div>
</div>
@endsection
