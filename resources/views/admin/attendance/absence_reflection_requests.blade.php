@extends('layouts.app')

@section('title', 'Absence Reflection Approvals - Maptech')

@section('content')
<div class="content-wrapper">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">Absence Reflection Approvals</h1>
            @if(auth()->user()->hasRole('HR Admin'))
                <p class="text-muted mb-0">Review employee reflections first. Approved reflections go to a Super Admin for final approval.</p>
            @else
                <p class="text-muted mb-0">Give final approval to reflections already approved by HR.</p>
            @endif
        </div>
        <a class="btn btn-outline-secondary" href="{{ route('admin.attendance.hr-admin') }}">Back to attendance</a>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Employee</th>
                        <th>Attendance date</th>
                        <th>Reflection</th>
                        <th>HR review</th>
                        <th>Decision</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($reflectionRequests as $reflectionRequest)
                        <tr>
                            <td>
                                <strong>{{ $reflectionRequest->attendance?->employee?->full_name ?? 'Unknown employee' }}</strong>
                                <small class="d-block text-muted">{{ $reflectionRequest->attendance?->employee?->employee_id ?? '-' }}</small>
                                <small class="d-block text-muted">Submitted {{ $reflectionRequest->created_at?->format('M d, Y h:i A') }}</small>
                            </td>
                            <td>{{ $reflectionRequest->attendance?->attendance_date?->format('M d, Y') ?? '-' }}</td>
                            <td class="text-break">{{ $reflectionRequest->reflection }}</td>
                            <td>
                                @if($reflectionRequest->hrReviewer)
                                    {{ $reflectionRequest->hrReviewer->name }}
                                    @if($reflectionRequest->hr_reviewed_at)
                                        <small class="d-block text-muted">{{ $reflectionRequest->hr_reviewed_at->format('M d, Y h:i A') }}</small>
                                    @endif
                                    @if($reflectionRequest->hr_decision_reason)
                                        <small class="d-block text-muted">{{ $reflectionRequest->hr_decision_reason }}</small>
                                    @endif
                                @else
                                    <span class="text-muted">Awaiting HR review</span>
                                @endif
                            </td>
                            <td>
                                @if(auth()->user()->hasRole('HR Admin'))
                                    <form method="POST" action="{{ route('admin.attendance.absence-reflections.hr-review', $reflectionRequest) }}">
                                @else
                                    <form method="POST" action="{{ route('admin.attendance.absence-reflections.admin-review', $reflectionRequest) }}">
                                @endif
                                    @csrf
                                    <label class="visually-hidden" for="decision-reason-{{ $reflectionRequest->id }}">Decision reason</label>
                                    <textarea
                                        id="decision-reason-{{ $reflectionRequest->id }}"
                                        name="decision_reason"
                                        class="form-control form-control-sm mb-2"
                                        rows="2"
                                        maxlength="1000"
                                        placeholder="Required when denying"></textarea>
                                    <div class="d-flex gap-2">
                                        @if(auth()->user()->hasRole('HR Admin'))
                                            <button type="submit" name="decision" value="approved" class="btn btn-sm btn-success">Approve for admin</button>
                                        @else
                                            <button type="submit" name="decision" value="approved" class="btn btn-sm btn-success">Final approve</button>
                                        @endif
                                        <button type="submit" name="decision" value="denied" class="btn btn-sm btn-danger">Deny</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">There are no reflections awaiting your review.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($reflectionRequests->hasPages())
            <div class="p-3 border-top">{{ $reflectionRequests->links() }}</div>
        @endif
    </div>
</div>
@endsection
