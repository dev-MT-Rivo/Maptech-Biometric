<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>
        @if(($scope ?? 'single') === 'all')
            Attendance Receipt - All Employees
        @else
            Attendance Receipt - {{ $employee?->full_name ?? 'Employee' }}
        @endif
    </title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            margin: 0;
            background: #eef2f7;
            color: #111827;
            font-family: Arial, Helvetica, sans-serif;
        }

        .page {
            max-width: 1120px;
            margin: 18px auto;
            background: #fff;
            border: 2px solid #c9ced6;
            border-radius: 10px;
            padding: 18px 18px 22px;
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.08);
        }

        .receipt-toolbar {
            max-width: 1120px;
            margin: 18px auto 0;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            align-items: center;
            padding: 0 2px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 18px;
            margin-bottom: 14px;
        }

        .logo {
            display: block;
            width: 300px;
            height: auto;
            flex: 0 0 auto;
        }

        .header-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .kicker {
            font-size: .78rem;
            letter-spacing: .14em;
            font-weight: 700;
            color: #6b7280;
            text-transform: uppercase;
        }

        .title {
            font-size: 2rem;
            font-weight: 800;
            line-height: 1.1;
            margin: 2px 0 4px;
        }

        .subtitle {
            color: #6b7280;
            font-size: .95rem;
        }

        .meta {
            font-size: .95rem;
            line-height: 1.6;
            color: #374151;
            text-align: right;
        }

        .section-bar {
            height: 10px;
            border-radius: 999px;
            background: linear-gradient(90deg, #4b5563, #6b7280);
            margin: 10px 0 14px;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            border: 1px solid #cfd6de;
            border-bottom: none;
        }

        .cell {
            min-height: 72px;
            padding: 12px 14px;
            border-right: 1px solid #cfd6de;
            border-bottom: 1px solid #cfd6de;
            background: #fff;
        }

        .cell:nth-child(3n) {
            border-right: none;
        }

        .label {
            font-size: .72rem;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: .08em;
            margin-bottom: 4px;
            font-weight: 700;
        }

        .value {
            font-size: 1rem;
            font-weight: 700;
            color: #111827;
        }

        .section-header {
            background: #5f6368;
            color: #fff;
            padding: 8px 12px;
            font-size: .92rem;
            font-weight: 700;
            border-radius: 4px;
            margin: 2px 0 8px;
        }

        .report-table thead th {
            background: #4b5563;
            color: #fff;
            font-weight: 700;
            text-transform: uppercase;
            font-size: .78rem;
        }

        .report-table {
            width: 100%;
            table-layout: fixed;
        }

        .report-table th,
        .report-table td {
            min-width: 0;
        }

        .report-table td,
        .report-table th {
            vertical-align: middle;
            font-size: .92rem;
            white-space: normal;
            overflow-wrap: anywhere;
        }

        .rfme-details-table {
            table-layout: fixed !important;
        }

        .rfme-details-table td,
        .rfme-details-table th {
            white-space: normal !important;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .rfme-details-table tbody tr {
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .signoff {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 24px;
            margin-top: 28px;
        }

        .sign-line {
            border-bottom: 1px solid #111827;
            height: 26px;
        }

        .sign-label {
            margin-top: 6px;
            font-size: .82rem;
            color: #374151;
            font-weight: 600;
        }

        .footer {
            margin-top: 16px;
            padding-top: 10px;
            border-top: 1px solid #d1d5db;
            text-align: center;
            font-size: .9rem;
            color: #6b7280;
        }

        @media print {
            @page {
                size: A4 portrait;
                margin: 10mm;
            }

            body {
                background: #fff;
                color: #000;
            }

            .page {
                margin: 0;
                padding: 0;
                border: none;
                box-shadow: none;
                border-radius: 0;
                max-width: none;
            }

            .table-responsive {
                overflow: visible !important;
            }

            .section-header {
                break-after: avoid-page;
                page-break-after: avoid;
            }

            .meta,
            .label,
            .sign-label,
            .value,
            .section-header,
            .report-table,
            .report-table td,
            .report-table th {
                color: #000 !important;
            }

            .section-bar {
                height: 0;
                border-top: 2px solid #000;
                background: none;
            }

            .grid,
            .cell,
            .report-table,
            .report-table td,
            .report-table th {
                border-color: #000 !important;
            }

            .section-header,
            .report-table thead th {
                background: #fff !important;
                border-color: #000 !important;
                color: #000 !important;
            }

            .footer {
                border-top-color: #000;
                color: #000;
            }

            .no-print {
                display: none !important;
            }

            .report-table {
                border-collapse: collapse !important;
                width: 100% !important;
                table-layout: fixed !important;
            }

            .report-table thead {
                display: table-header-group;
            }

            .report-table tbody tr {
                break-inside: avoid;
                page-break-inside: avoid;
            }

            .attendance-detail-table th,
            .attendance-detail-table td,
            .overtime-details-table th,
            .overtime-details-table td,
            .rfme-details-table th,
            .rfme-details-table td {
                padding: 3px 4px !important;
                font-size: .68rem;
                line-height: 1.1;
            }

            .report-table td,
            .report-table th {
                padding: 3px 4px !important;
                font-size: .68rem;
                line-height: 1.15;
                white-space: normal !important;
                overflow-wrap: anywhere;
            }

        }
    </style>
</head>
<body>
    <div class="receipt-toolbar no-print">
        <button type="button" class="btn btn-primary" onclick="window.print()">Print</button>
        @if(auth()->user()->hasRole('HR Admin'))
        <a href="{{ route('admin.attendance.hr-admin', array_filter(['date_from' => $dateFrom ?? $date, 'date_to' => $dateTo ?? $date, 'employee_id' => $employee?->id])) }}" class="btn btn-outline-secondary">Back</a>
        @else
        <a href="{{ route('admin.attendance.index', ['date' => $dateFrom ?? $date, 'employee_id' => $employee?->id]) }}" class="btn btn-outline-secondary">Back</a>
        @endif
    </div>

    <div class="page">
        <div class="header">
            <div class="header-left">
                <img class="logo" src="{{ asset('images/maptech-logo.png') }}" alt="Maptech Information Solutions Inc.">
            </div>
            <div class="meta">
                <div><strong>Printed:</strong> {{ now()->format('M d, Y h:i A') }}</div>
                <div>
                    <strong>Report Range:</strong>
                    @if(($dateFrom ?? null) && ($dateTo ?? null) && $dateFrom !== $dateTo)
                        {{ \Illuminate\Support\Carbon::parse($dateFrom)->format('M d, Y') }} - {{ \Illuminate\Support\Carbon::parse($dateTo)->format('M d, Y') }}
                    @else
                        {{ \Illuminate\Support\Carbon::parse($dateFrom ?? $date)->format('M d, Y') }}
                    @endif
                </div>
            </div>
        </div>

        <div class="section-bar"></div>

        <div class="grid mb-4">
            @if(($scope ?? 'single') === 'all')
                <div class="cell">
                    <div class="label">Report Scope</div>
                    <div class="value">All Employees</div>
                </div>
                <div class="cell">
                    <div class="label">Report Date</div>
                    <div class="value">
                        @if(($dateFrom ?? null) && ($dateTo ?? null) && $dateFrom !== $dateTo)
                            {{ \Illuminate\Support\Carbon::parse($dateFrom)->format('M d, Y') }} - {{ \Illuminate\Support\Carbon::parse($dateTo)->format('M d, Y') }}
                        @else
                            {{ \Illuminate\Support\Carbon::parse($dateFrom ?? $date)->format('M d, Y') }}
                        @endif
                    </div>
                </div>
                <div class="cell">
                    <div class="label">Employees Included</div>
                    <div class="value">{{ $totalEmployees ?? 0 }}</div>
                </div>
                <div class="cell">
                    <div class="label">Attendance Rows</div>
                    <div class="value">{{ $attendances->count() }}</div>
                </div>
                <div class="cell">
                    <div class="label">RFME</div>
                    <div class="value">Reason For Manual Encoding</div>
                </div>
                <div class="cell">
                    <div class="label">Generated At</div>
                    <div class="value">{{ now()->format('M d, Y h:i A') }}</div>
                </div>
            @else
                <div class="cell">
                    <div class="label">Employee Name</div>
                    <div class="value">{{ $employee?->full_name ?? 'Unknown' }}</div>
                </div>
                <div class="cell">
                    <div class="label">Employee ID</div>
                    <div class="value">{{ $employee?->employee_id ?? '-' }}</div>
                </div>
                <div class="cell">
                    <div class="label">Department</div>
                    <div class="value">{{ $employee?->department?->name ?? '-' }}</div>
                </div>
                <div class="cell">
                    <div class="label">Position</div>
                    <div class="value">{{ $employee?->position?->name ?? '-' }}</div>
                </div>
                <div class="cell">
                    <div class="label">Status</div>
                    <div class="value">{{ $employee?->status?->name ?? '-' }}</div>
                </div>
                <div class="cell">
                    <div class="label">Report Date</div>
                    <div class="value">
                        @if(($dateFrom ?? null) && ($dateTo ?? null) && $dateFrom !== $dateTo)
                            {{ \Illuminate\Support\Carbon::parse($dateFrom)->format('M d, Y') }} - {{ \Illuminate\Support\Carbon::parse($dateTo)->format('M d, Y') }}
                        @else
                            {{ \Illuminate\Support\Carbon::parse($dateFrom ?? $date)->format('M d, Y') }}
                        @endif
                    </div>
                </div>
            @endif
        </div>

        <div class="section-header">Attendance Detail</div>
        @php
            $rfmeEntries = $attendances->flatMap(function ($attendance) {
                return collect($attendance->timeCorrectionEntries())
                    ->map(fn ($entry) => ['attendance' => $attendance, 'entry' => $entry]);
            });
        @endphp
        <div class="table-responsive">
            <table class="table table-bordered report-table attendance-detail-table mb-0">
                <colgroup>
                    @if(($scope ?? 'single') === 'all')
                        <col style="width: 15%">
                        <col style="width: 11%">
                        <col style="width: 10%">
                        <col style="width: 9%">
                        <col style="width: 9%">
                        <col style="width: 10%">
                        <col style="width: 12%">
                        <col style="width: 24%">
                    @else
                        <col style="width: 16%">
                        <col style="width: 14%">
                        <col style="width: 14%">
                        <col style="width: 12%">
                        <col style="width: 16%">
                        <col style="width: 28%">
                    @endif
                </colgroup>
                <thead>
                    <tr>
                        @if(($scope ?? 'single') === 'all')
                            <th>Employee</th>
                            <th>Employee ID</th>
                        @endif
                        <th>Date</th>
                        <th>Check In</th>
                        <th>Check Out</th>
                        <th>Status</th>
                        <th>No. of Hours Undertime</th>
                        <th>Absence Reflection</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($attendances as $attendance)
                        <tr>
                            @if(($scope ?? 'single') === 'all')
                                <td>{{ $attendance->employee?->full_name ?? 'Unknown' }}</td>
                                <td>{{ $attendance->employee?->employee_id ?? '-' }}</td>
                            @endif
                            <td>{{ $attendance->attendance_date?->format('M d, Y') ?? $date }}</td>
                            <td>{{ $attendance->check_in_time ? \Illuminate\Support\Carbon::parse($attendance->check_in_time)->format('h:i:s A') : '-' }}</td>
                            <td>{{ $attendance->check_out_time ? \Illuminate\Support\Carbon::parse($attendance->check_out_time)->format('h:i:s A') : '-' }}</td>
                            <td>{{ $attendance->status }}</td>
                            <td>{{ $attendance->lateUndertimeDuration() }}</td>
                            <td>
                                {{ $attendance->status === 'Absent' ? ($attendance->absence_reflection ?: 'Not submitted') : '—' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ (($scope ?? 'single') === 'all') ? 8 : 6 }}" class="text-center text-muted py-4">
                                @if(($scope ?? 'single') === 'all')
                                    No attendance found for all employees in the selected date range.
                                @else
                                    No attendance found for this employee in the selected date range.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($overtimePunches->isNotEmpty())
            <div class="section-header mt-4">Overtime Punches</div>
            <p class="small text-muted">Overtime In/Out biometric punches are listed separately from regular Check In/Out.</p>
            <div class="table-responsive">
                <table class="table table-bordered report-table overtime-details-table mb-0">
                    <colgroup>
                        @if(($scope ?? 'single') === 'all')
                            <col style="width: 10%">
                            <col style="width: 17%">
                            <col style="width: 12%">
                            <col style="width: 12%">
                            <col style="width: 12%">
                            <col style="width: 15%">
                            <col style="width: 10%">
                            <col style="width: 12%">
                        @else
                            <col style="width: 12%">
                            <col style="width: 15%">
                            <col style="width: 15%">
                            <col style="width: 20%">
                            <col style="width: 18%">
                            <col style="width: 20%">
                        @endif
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Date</th>
                            @if(($scope ?? 'single') === 'all')
                                <th>Employee</th>
                                <th>Employee ID</th>
                            @endif
                            <th>Overtime In</th>
                            <th>Overtime Out</th>
                            <th>Overtime Duration (H.MM)</th>
                            <th>HR Approval</th>
                            <th>Admin Approval</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($overtimePunches as $punches)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($punches['date'])->format('M d, Y') }}</td>
                                @if(($scope ?? 'single') === 'all')
                                    <td>{{ $punches['employee']?->full_name ?? 'Unknown' }}</td>
                                    <td>{{ $punches['employee_id'] ?? '-' }}</td>
                                @endif
                                <td>{{ $punches['overtime_in'] ?: '-' }}</td>
                                <td>{{ $punches['overtime_out'] ?: '-' }}</td>
                                <td>{{ $punches['overtime_duration'] ?? '-' }}</td>
                                <td>{{ $punches['hr_approval'] }}</td>
                                <td>{{ $punches['admin_approval'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if($rfmeEntries->isNotEmpty())
            <div class="section-header mt-4">RFME Details</div>
            <div class="table-responsive">
                <table class="table table-bordered report-table rfme-details-table mb-0">
                    <colgroup>
                        @if(($scope ?? 'single') === 'all')
                            <col style="width: 17%">
                            <col style="width: 12%">
                            <col style="width: 12%">
                            <col style="width: 12%">
                            <col style="width: 12%">
                            <col style="width: 35%">
                        @else
                            <col style="width: 15%">
                            <col style="width: 15%">
                            <col style="width: 15%">
                            <col style="width: 55%">
                        @endif
                    </colgroup>
                    <thead>
                        <tr>
                            @if(($scope ?? 'single') === 'all')
                                <th>Employee</th>
                                <th>Employee ID</th>
                            @endif
                            <th>Date</th>
                            <th>Field</th>
                            <th>Time</th>
                            <th>Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rfmeEntries as $rfme)
                            <tr>
                                @if(($scope ?? 'single') === 'all')
                                    <td>{{ $rfme['attendance']->employee?->full_name ?? 'Unknown' }}</td>
                                    <td>{{ $rfme['attendance']->employee?->employee_id ?? '-' }}</td>
                                @endif
                                <td>{{ $rfme['attendance']->attendance_date?->format('M d, Y') ?? '-' }}</td>
                                <td>{{ ucfirst($rfme['entry']['field']) }}</td>
                                <td>{{ $rfme['entry']['time'] }}</td>
                                <td>{{ $rfme['entry']['reason'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="small text-muted mt-2"><strong>RFME</strong> = Reason For Manual Encoding</div>

        <div class="signoff">
            <div>
                <div class="sign-line"></div>
                <div class="sign-label">Prepared By</div>
            </div>
            <div>
                <div class="sign-line"></div>
                <div class="sign-label">Verified By</div>
            </div>
            <div>
                <div class="sign-line"></div>
                <div class="sign-label">Employee Acknowledgment</div>
            </div>
        </div>

    </div>

</body>
</html>
