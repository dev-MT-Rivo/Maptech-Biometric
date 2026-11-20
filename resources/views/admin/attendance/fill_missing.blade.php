@extends('layouts.app')

@section('title', 'Fill Missing Attendance Time')

@section('content')
<div class="content-wrapper">
    <div class="row mb-4 align-items-center">
        <div class="col-md-8">
            <h1 class="h3"><i class="fas fa-edit"></i> Fill Missing Attendance Time</h1>
            <div class="text-muted">
                {{ $attendance->employee?->full_name ?? 'Unknown employee' }}
                ({{ $attendance->employee?->employee_id ?? '-' }})
                &middot; {{ $attendance->attendance_date?->format('M d, Y') }}
            </div>
        </div>
        <div class="col-md-4 text-md-end mt-3 mt-md-0">
            <a href="{{ route('admin.attendance.hr-admin', $filters) }}" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i> Back to HR Attendance
            </a>
        </div>
    </div>

    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            <div class="fw-bold">Please fix the following errors:</div>
            <ul class="mb-0">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card p-4">
        <p class="text-muted">Only missing punch times can be entered here. Existing times cannot be overwritten.</p>

        <form method="POST" action="{{ route('admin.attendance.fill-missing.store', $attendance) }}">
            @csrf
            @foreach($filters as $key => $value)
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endforeach

            <div class="row g-3">
                @if($attendance->check_in_time === null)
                    <div class="col-md-6">
                        <label class="form-label" for="check_in_time">Check In</label>
                        <input id="check_in_time" type="time" name="check_in_time" class="form-control @error('check_in_time') is-invalid @enderror" step="1" value="{{ old('check_in_time') }}" @required($attendance->check_out_time !== null)>
                        @error('check_in_time')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                @else
                    <div class="col-md-6">
                        <label class="form-label">Check In</label>
                        <div class="form-control bg-light">{{ \Illuminate\Support\Carbon::parse($attendance->check_in_time)->format('h:i:s A') }} <span class="text-muted">(already recorded)</span></div>
                    </div>
                @endif

                @if($attendance->check_out_time === null)
                    <div class="col-md-6">
                        <label class="form-label" for="check_out_time">Check Out</label>
                        <input id="check_out_time" type="time" name="check_out_time" class="form-control @error('check_out_time') is-invalid @enderror" step="1" value="{{ old('check_out_time') }}" @required($attendance->check_in_time !== null)>
                        @error('check_out_time')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="check_out_date">Check-out Date</label>
                        <input id="check_out_date" type="date" name="check_out_date" class="form-control @error('check_out_date') is-invalid @enderror" value="{{ old('check_out_date') }}" min="{{ $attendance->attendance_date?->toDateString() }}">
                        <small class="text-muted">Leave blank for a same-day checkout.</small>
                        @error('check_out_date')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                @else
                    <div class="col-md-6">
                        <label class="form-label">Check Out</label>
                        <div class="form-control bg-light">{{ \Illuminate\Support\Carbon::parse($attendance->check_out_time)->format('h:i:s A') }} <span class="text-muted">(already recorded)</span></div>
                    </div>
                @endif
            </div>

            <p class="small text-muted mt-3 mb-0">At least one missing check-in or check-out time is required. Attendance status is recalculated from the recorded times.</p>

            <div class="mt-4 d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-1"></i> Save Missing Time
                </button>
                <a href="{{ route('admin.attendance.hr-admin', $filters) }}" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>
@endsection
