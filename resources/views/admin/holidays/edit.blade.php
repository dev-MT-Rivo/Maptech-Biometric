@extends('layouts.app')

@section('title', 'Edit Holiday')

@section('content')
<div class="content-wrapper">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h3 mb-0">Edit Holiday</h1>
        <a href="{{ route('admin.holidays.index') }}" class="btn btn-secondary">Back</a>
    </div>

    <div class="card p-4">
        <form method="POST" action="{{ route('admin.holidays.update', $holiday) }}">
            @csrf
            @method('PUT')
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="name" class="form-label">Holiday Name</label>
                    <input id="name" name="name" type="text" class="form-control" value="{{ old('name', $holiday->name) }}" maxlength="150" required>
                    @error('name')<div class="text-danger">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="date" class="form-label">Date</label>
                    <input id="date" name="date" type="date" class="form-control" value="{{ old('date', $holiday->date->format('Y-m-d')) }}" required>
                    @error('date')<div class="text-danger">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="type" class="form-label">Holiday Type</label>
                    <select id="type" name="type" class="form-select" required>
                        <option value="">Select a type</option>
                        <option value="regular" @selected(old('type', $holiday->type) === 'regular')>Regular Holiday</option>
                        <option value="special_non_working" @selected(old('type', $holiday->type) === 'special_non_working')>Special Non-Working Holiday</option>
                    </select>
                    @error('type')<div class="text-danger">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label for="description" class="form-label">Description <span class="text-muted">(optional)</span></label>
                    <textarea id="description" name="description" class="form-control" rows="3" maxlength="2000">{{ old('description', $holiday->description) }}</textarea>
                    @error('description')<div class="text-danger">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="mt-4">
                <button type="submit" class="btn btn-primary">Update Holiday</button>
            </div>
        </form>
    </div>
</div>
@endsection
