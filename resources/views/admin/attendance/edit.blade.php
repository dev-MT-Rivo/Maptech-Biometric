@extends('layouts.app')

@section('title', 'Edit Attendance')

@section('content')
<div class="content-wrapper">
    <div class="row mb-4 align-items-center">
        <div class="col-md-8">
            <h1 class="h3"><i class="fas fa-edit"></i> Edit Attendance</h1>
            <div class="text-muted">
                {{ $attendance->employee?->full_name ?? 'Unknown employee' }}
                ({{ $attendance->employee?->employee_id ?? '-' }})
                &middot; {{ $attendance->attendance_date?->format('M d, Y') }}
            </div>
        </div>
        <div class="col-md-4 text-md-end mt-3 mt-md-0">
            <a href="{{ route('admin.attendance.index', ['date' => $attendance->attendance_date?->toDateString()]) }}" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i> Back to Attendance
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
        <form method="POST" action="{{ route('admin.attendance.update', $attendance) }}">
            @csrf
            @method('PUT')

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="check_in_time">Check In</label>
                    <input id="check_in_time" type="time" name="check_in_time" class="form-control @error('check_in_time') is-invalid @enderror" step="1" value="{{ old('check_in_time', $attendance->check_in_time) }}">
                    @error('check_in_time')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="check_out_time">Check Out</label>
                    <input id="check_out_time" type="time" name="check_out_time" class="form-control @error('check_out_time') is-invalid @enderror" step="1" value="{{ old('check_out_time', $attendance->check_out_time) }}">
                    @error('check_out_time')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="check_out_date">Check-out Date</label>
                    <input id="check_out_date" type="date" name="check_out_date" class="form-control @error('check_out_date') is-invalid @enderror" value="{{ old('check_out_date', $attendance->check_out_date?->toDateString()) }}" min="{{ $attendance->attendance_date?->toDateString() }}">
                    <small class="text-muted">Leave blank for a same-day checkout.</small>
                    @error('check_out_date')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="status">Status</label>
                    <select id="status" name="status" class="form-select">
                        @foreach(['Present', 'Late', 'Undertime', 'Half Day', 'Absent', 'Leave', 'Overtime'] as $status)
                            <option value="{{ $status }}" @selected(old('status', $attendance->status) === $status)>{{ $status }}</option>
                        @endforeach
                    </select>
                    <small class="text-muted">When a check-in or checkout time is entered, attendance status is recalculated from the times.</small>
                </div>
                <div class="col-12">
                    <label class="form-label" for="overtime_reason">Overtime Reason</label>
                    <input id="overtime_reason" type="text" name="overtime_reason" class="form-control @error('overtime_reason') is-invalid @enderror" value="{{ old('overtime_reason', $attendance->overtime_reason) }}" placeholder="Required for overtime">
                    @error('overtime_reason')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label class="form-label" for="absence_reflection">Absence Reflection</label>
                    <textarea id="absence_reflection" name="absence_reflection" class="form-control @error('absence_reflection') is-invalid @enderror" rows="3" maxlength="2000" placeholder="Clear this field to remove the absence reflection">{{ old('absence_reflection', $attendance->absence_reflection) }}</textarea>
                    <small class="text-muted">Leave blank to remove the submitted absence reflection.</small>
                    @error('absence_reflection')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label class="form-label" for="notes">Notes</label>
                    <textarea id="notes" name="notes" class="form-control @error('notes') is-invalid @enderror" rows="3">{{ old('notes', $attendance->notes) }}</textarea>
                    @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>

            <div class="mt-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-1"></i> Save Attendance
                </button>
                <a href="{{ route('admin.attendance.index', ['date' => $attendance->attendance_date?->toDateString()]) }}" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>
@endsection
