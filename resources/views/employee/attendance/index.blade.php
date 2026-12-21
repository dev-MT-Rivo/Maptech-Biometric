@extends('layouts.app')

@section('title', 'My Attendance - Maptech\'s Employee System')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title"><i class="fas fa-clock"></i> My Attendance</h1>
        <p class="page-subtitle">Review your attendance and submit a reflection for any day marked absent.</p>
    </div>
</div>

<div class="card mb-4 no-print">
    <div class="card-body">
        <form method="GET" action="{{ route('employee.attendance.index') }}" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label">From</label>
                <input type="date" name="date_from" value="{{ $dateFrom }}" class="form-control">
            </div>
            <div class="col-md-4">
                <label class="form-label">To</label>
                <input type="date" name="date_to" value="{{ $dateTo }}" class="form-control">
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary">Filter</button>
                <button type="button" class="btn btn-outline-primary" onclick="window.print()"><i class="fas fa-print me-1"></i> Print</button>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 mb-4 no-print">
    <div class="col-md-6 col-xl-3">
        <div class="stat-card">
            <div>
                <div class="stat-label">Present</div>
                <div class="stat-value">{{ $totalPresent }}</div>
            </div>
            <div class="stat-icon" style="background:#f0fdf4; color:#22c55e;"><i class="fas fa-check"></i></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="stat-card">
            <div>
                <div class="stat-label">Undertime</div>
                <div class="stat-value">{{ $totalUndertime }}</div>
            </div>
            <div class="stat-icon" style="background:#fef2f2; color:#ef4444;"><i class="fas fa-hourglass-half"></i></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="stat-card">
            <div>
                <div class="stat-label">Late</div>
                <div class="stat-value">{{ $totalLate }}</div>
            </div>
            <div class="stat-icon" style="background:#fff7ed; color:#f97316;"><i class="fas fa-clock"></i></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="stat-card">
            <div>
                <div class="stat-label">Absent</div>
                <div class="stat-value">{{ $totalAbsent }}</div>
            </div>
            <div class="stat-icon" style="background:#fef2f2; color:#ef4444;"><i class="fas fa-user-slash"></i></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="stat-card">
            <div>
                <div class="stat-label">Leave</div>
                <div class="stat-value">{{ $totalLeave }}</div>
            </div>
            <div class="stat-icon" style="background:#f5f3ff; color:#8b5cf6;"><i class="fas fa-umbrella-beach"></i></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="stat-card">
            <div>
                <div class="stat-label">Rest Day</div>
                <div class="stat-value">{{ $totalRestDay }}</div>
            </div>
            <div class="stat-icon" style="background:#f3f4f6; color:#6b7280;"><i class="fas fa-bed"></i></div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="fas fa-file-invoice me-2 text-muted"></i>Attendance Records</span>
        <span class="badge bg-primary">Attendance is read-only; reflections require approval</span>
    </div>
    <div class="card-body p-0">
        <div class="px-3 pt-3 text-muted small"><strong>RFME</strong> = Reason For Manual Encoding</div>
        <div class="table-responsive print-table">
            <table class="table table-striped mb-0">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Check In</th>
                        <th>Check-out Date</th>
                        <th>Check Out</th>
                        <th>Status</th>
                        <th>No. of Hours Undertime</th>
                        <th>RFME</th>
                        <th>Absence Reflection</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($attendances as $attendance)
                        @php
                            $timeCorrectionEntries = $attendance->timeCorrectionEntries();
                        @endphp
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($attendance->attendance_date)->format('M d, Y') }}</td>
                            <td>{{ $attendance->check_in_time ? \Illuminate\Support\Carbon::parse($attendance->check_in_time)->format('h:i:s A') : '-' }}</td>
                            <td>{{ $attendance->check_out_time ? ($attendance->check_out_date?->format('M d, Y') ?? $attendance->attendance_date?->format('M d, Y') ?? '-') : '-' }}</td>
                            <td>{{ $attendance->check_out_time ? \Illuminate\Support\Carbon::parse($attendance->check_out_time)->format('h:i:s A') : '-' }}</td>
                            <td>
                                @php
                                    $statusClass = match($attendance->status) {
                                        'Present' => 'bg-success',
                                        'Late' => 'bg-warning',
                                        'Undertime' => 'bg-danger',
                                        'Absent' => 'bg-danger',
                                        'Leave' => 'bg-info',
                                        'Overtime' => 'bg-overtime',
                                        default => 'bg-secondary',
                                    };
                                @endphp
                                <span class="badge {{ $statusClass }}">{{ $attendance->status }}</span>
                            </td>
                            <td>{{ $attendance->lateUndertimeDuration() }}</td>
                            <td>
                                @foreach($timeCorrectionEntries as $entry)
                                    <div class="small"><strong>{{ ucfirst($entry['field']) }}:</strong> {{ $entry['reason'] }}</div>
                                @endforeach
                                @if($timeCorrectionEntries === [])
                                    <span>—</span>
                                @endif
                            </td>
                            <td>
                                @php
                                    $latestReflectionRequest = $attendance->absenceReflectionRequests->sortByDesc('id')->first();
                                @endphp
                                @if($attendance->absence_reflection)
                                    <div>{{ $attendance->absence_reflection }}</div>
                                @else
                                    <span>{{ $attendance->status === 'Absent' ? 'No reflection on file' : '—' }}</span>
                                @endif
                                @if($latestReflectionRequest)
                                    <span class="badge {{ in_array($latestReflectionRequest->status, ['Pending HR Approval', 'Pending Admin Approval'], true) ? 'bg-warning text-dark' : ($latestReflectionRequest->status === 'Approved' ? 'bg-success' : 'bg-danger') }} d-block mt-1">
                                        {{ $latestReflectionRequest->status }}
                                    </span>
                                    @if($latestReflectionRequest->hr_decision_reason)
                                        <small class="d-block text-muted">HR: {{ $latestReflectionRequest->hr_decision_reason }}</small>
                                    @endif
                                    @if($latestReflectionRequest->admin_decision_reason)
                                        <small class="d-block text-muted">Admin: {{ $latestReflectionRequest->admin_decision_reason }}</small>
                                    @endif
                                @endif
                                @if($attendance->status === 'Absent' && blank($attendance->absence_reflection) && ! in_array($latestReflectionRequest?->status, ['Pending HR Approval', 'Pending Admin Approval'], true))
                                    <form method="POST" action="{{ route('employee.attendance.absence-reflections.store', $attendance) }}" class="no-print mt-2">
                                        @csrf
                                        <input type="hidden" name="date_from" value="{{ $dateFrom }}">
                                        <input type="hidden" name="date_to" value="{{ $dateTo }}">
                                        <label class="visually-hidden" for="absence-reflection-{{ $attendance->id }}">Absence reflection</label>
                                        <textarea id="absence-reflection-{{ $attendance->id }}" name="reflection" class="form-control form-control-sm mb-2" rows="3" maxlength="2000" required placeholder="Explain your absence"></textarea>
                                        <button type="submit" class="btn btn-sm btn-outline-primary">
                                            {{ $latestReflectionRequest ? 'Submit updated reflection' : 'Submit reflection' }}
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">No attendance records found in the selected date range.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<style>
    @media print {
        @page {
            size: landscape;
            margin: 12mm;
        }

        html,
        body {
            width: 100% !important;
            height: auto !important;
            min-height: 0 !important;
            overflow: visible !important;
            background: #fff !important;
            color: #111827 !important;
        }

        .app-navbar,
        .app-sidebar,
        .sidebar-overlay,
        .no-print {
            display: none !important;
        }

        .app-shell {
            display: block !important;
            width: 100% !important;
            height: auto !important;
            min-height: 0 !important;
            overflow: visible !important;
        }

        .app-main {
            display: block !important;
            width: 100% !important;
            min-width: 0 !important;
            max-width: none !important;
            height: auto !important;
            min-height: 0 !important;
            overflow: visible !important;
            padding: 0 !important;
            margin: 0 !important;
            background: #fff !important;
        }

        .page-header {
            display: block !important;
            margin: 0 0 12px !important;
        }

        .page-title {
            color: #111827 !important;
            font-size: 18pt !important;
        }

        .page-title i {
            display: none !important;
        }

        .card {
            box-shadow: none !important;
            border: 1px solid #d1d5db !important;
        }

        .table-responsive,
        .print-table {
            display: block !important;
            width: 100% !important;
            max-width: none !important;
            overflow: visible !important;
        }

        .print-table table {
            width: 100% !important;
            min-width: 0 !important;
            table-layout: fixed !important;
        }

        .print-table thead {
            display: table-header-group;
        }

        .print-table tr {
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .print-table th,
        .print-table td {
            padding: 4px !important;
            font-size: 8pt !important;
            white-space: normal !important;
            overflow-wrap: anywhere;
        }

        .print-table th:nth-child(1),
        .print-table td:nth-child(1) { width: 10%; }
        .print-table th:nth-child(2),
        .print-table td:nth-child(2) { width: 11%; }
        .print-table th:nth-child(3),
        .print-table td:nth-child(3) { display: none !important; }
        .print-table th:nth-child(4),
        .print-table td:nth-child(4) { width: 11%; }
        .print-table th:nth-child(5),
        .print-table td:nth-child(5) { width: 10%; }
        .print-table th:nth-child(6),
        .print-table td:nth-child(6) { width: 9%; }
        .print-table th:nth-child(7),
        .print-table td:nth-child(7) { width: 15%; }
        .print-table th:nth-child(8),
        .print-table td:nth-child(8) { width: 34%; }

        .badge {
            color: #111827 !important;
            background: transparent !important;
            border: 1px solid #6b7280;
        }
    }
</style>
@endsection
