@extends('layouts.app')

@section('title', 'Biometrics Logs')

@section('content')
<div class="content-wrapper biometric-logs-page">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h1 class="h3 mb-1"><i class="fas fa-fingerprint me-2"></i>Biometrics Logs</h1>
            <p class="text-muted mb-0">Raw attendance punches received from devices and imported ATTLOG files.</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if(auth()->user()->hasRole('Super Admin'))
                <a class="btn btn-outline-primary @if(request()->routeIs('admin.attendance.import*')) active @endif" href="{{ route('admin.attendance.import') }}">
                    <i class="fas fa-file-import me-1"></i> Import .dat
                </a>
            @endif
            <span class="badge bg-secondary">{{ number_format($logs->total()) }} records</span>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-body">
            <form method="GET" action="{{ route('admin.biometric-logs.index') }}" class="row g-3 align-items-end">
                <div class="col-sm-6 col-lg-2">
                    <label class="form-label" for="date_from">From</label>
                    <input class="form-control" type="date" id="date_from" name="date_from" value="{{ $filters['date_from'] ?? '' }}">
                </div>
                <div class="col-sm-6 col-lg-2">
                    <label class="form-label" for="date_to">To</label>
                    <input class="form-control" type="date" id="date_to" name="date_to" value="{{ $filters['date_to'] ?? '' }}">
                </div>
                <div class="col-sm-6 col-lg-2">
                    <label class="form-label" for="pin">PIN</label>
                    <input class="form-control" type="search" id="pin" name="pin" value="{{ $filters['pin'] ?? '' }}" placeholder="Search PIN">
                </div>
                <div class="col-sm-6 col-lg-2">
                    <label class="form-label" for="status">Status</label>
                    <select class="form-select" id="status" name="status">
                        <option value="">All statuses</option>
                        @foreach(['0' => 'Check In', '1' => 'Check Out', '2' => 'Break Out', '3' => 'Break In', '4' => 'Overtime In', '5' => 'Overtime Out'] as $code => $label)
                            <option value="{{ $code }}" @selected(($filters['status'] ?? '') === (string) $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6 col-lg-2">
                    <label class="form-label" for="source">Received via</label>
                    <select class="form-select" id="source" name="source">
                        <option value="">All sources</option>
                        @foreach(['dat_import' => 'DAT Upload', 'adms_push' => 'Device Push', 'device_pull' => 'Device Pull', 'webhook' => 'Webhook'] as $code => $label)
                            <option value="{{ $code }}" @selected(($filters['source'] ?? '') === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6 col-lg-2 d-flex gap-2">
                    <button class="btn btn-primary flex-grow-1" type="submit"><i class="fas fa-filter me-1"></i>Filter</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.biometric-logs.index') }}">Clear</a>
                </div>
            </form>
        </div>
    </div>

    @if($logs->isEmpty())
        <div class="card">
            <div class="card-body text-center text-muted py-5">
                <i class="fas fa-inbox fa-2x mb-3"></i>
                <p class="mb-0">No biometric logs match these filters.</p>
            </div>
        </div>
    @else
        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>PIN</th>
                            <th>DateTime</th>
                            <th>Verify</th>
                            <th>Status</th>
                            <th>WorkCode</th>
                            <th>Reserved</th>
                            <th>Employee</th>
                            <th>Source</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($logs as $log)
                            <tr>
                                <td class="text-nowrap">{{ $log->pin ?? '—' }}</td>
                                <td class="text-nowrap">{{ $log->occurred_at?->format('Y-m-d H:i:s') ?? 'Invalid or missing time' }}</td>
                                <td>{{ $log->verification_code ?? '—' }}</td>
                                <td>
                                    <span class="badge {{ in_array($log->status_code, ['0', '1'], true) ? 'bg-primary' : 'bg-secondary' }}">
                                        {{ $log->interpreted_status }}
                                    </span>
                                    @if($log->status_code !== null)
                                        <span class="small text-muted">({{ $log->status_code }})</span>
                                    @endif
                                </td>
                                <td>{{ $log->work_code ?? '—' }}</td>
                                <td>{{ $log->reserved ?? '—' }}</td>
                                <td>
                                    @if($log->employee)
                                        <span>{{ $log->employee->full_name }}</span>
                                    @else
                                        <span class="text-muted">Unmapped PIN</span>
                                    @endif
                                </td>
                                <td>
                                    <span>{{ $log->ingest_source_label }}</span>
                                    @if($log->source_reference)
                                        <div class="small text-muted text-truncate log-source-reference" title="{{ $log->source_reference }}">{{ $log->source_reference }}</div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-3 border-top">
                {{ $logs->links() }}
            </div>
        </div>
    @endif
</div>
@endsection

@section('styles')
<style>
    .biometric-logs-page .table { min-width: 1050px; }
    .biometric-logs-page .log-source-reference { max-width: 180px; }
</style>
@endsection
