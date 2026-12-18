@extends('layouts.app')

@section('title', 'Missing Punch Requests - Maptech')

@section('content')
<div class="content-wrapper">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">Missing Punch Requests</h1>
            <p class="text-muted mb-0">Review HR-submitted attendance corrections before they are added to the log.</p>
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
                        <th>Missing punch</th>
                        <th>Requested value</th>
                        <th>HR reason</th>
                        <th>Requested by</th>
                        <th>Status / decision</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($correctionRequests as $correctionRequest)
                        <tr>
                            <td>
                                <strong>{{ $correctionRequest->attendance?->employee?->full_name ?? 'Unknown employee' }}</strong>
                                <small class="d-block text-muted">{{ $correctionRequest->attendance?->employee?->employee_id ?? '-' }}</small>
                            </td>
                            <td>{{ $correctionRequest->attendance?->attendance_date?->format('M d, Y') ?? '-' }}</td>
                            <td>{{ $correctionRequest->time_field === 'check_in_time' ? 'Check-in' : 'Check-out' }}</td>
                            <td>
                                {{ \Illuminate\Support\Carbon::parse($correctionRequest->requested_time)->format('h:i:s A') }}
                                @if($correctionRequest->time_field === 'check_out_time' && $correctionRequest->check_out_date)
                                    <small class="d-block text-muted">{{ $correctionRequest->check_out_date->format('M d, Y') }}</small>
                                @endif
                            </td>
                            <td class="text-break">{{ $correctionRequest->reason }}</td>
                            <td>{{ $correctionRequest->requester?->name ?? 'Former user' }}</td>
                            <td>
                                @if($correctionRequest->status === 'Pending')
                                    <form method="POST" action="{{ route('admin.attendance.correction-requests.review', $correctionRequest) }}">
                                        @csrf
                                        <label class="visually-hidden" for="decision-reason-{{ $correctionRequest->id }}">Decision reason</label>
                                        <textarea
                                            id="decision-reason-{{ $correctionRequest->id }}"
                                            name="decision_reason"
                                            class="form-control form-control-sm mb-2"
                                            rows="2"
                                            maxlength="1000"
                                            placeholder="Required when denying"></textarea>
                                        <div class="d-flex gap-2">
                                            <button type="submit" name="decision" value="approved" class="btn btn-sm btn-success">Approve</button>
                                            <button type="submit" name="decision" value="denied" class="btn btn-sm btn-danger">Deny</button>
                                        </div>
                                    </form>
                                @else
                                    <span class="badge {{ $correctionRequest->status === 'Approved' ? 'bg-success' : 'bg-danger' }}">
                                        {{ $correctionRequest->status }}
                                    </span>
                                    <small class="d-block mt-1">
                                        {{ $correctionRequest->reviewer?->name ?? 'Former admin' }}
                                        @if($correctionRequest->reviewed_at)
                                            · {{ $correctionRequest->reviewed_at->format('M d, Y h:i A') }}
                                        @endif
                                    </small>
                                    @if($correctionRequest->decision_reason)
                                        <small class="d-block text-muted">{{ $correctionRequest->decision_reason }}</small>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">There are no missing-punch requests yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($correctionRequests->hasPages())
            <div class="p-3 border-top">{{ $correctionRequests->links() }}</div>
        @endif
    </div>
</div>
@endsection
