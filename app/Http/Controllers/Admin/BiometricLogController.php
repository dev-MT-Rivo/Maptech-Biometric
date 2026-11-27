<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BiometricLog;
use Illuminate\Http\Request;

class BiometricLogController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'pin' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:0,1,2,3,4,5'],
            'source' => ['nullable', 'in:dat_import,adms_push,device_pull,webhook'],
        ]);

        $query = BiometricLog::query()
            ->with(['employee', 'device'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $query->whereDate('occurred_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('occurred_at', '<=', $filters['date_to']);
        }
        if (! empty($filters['pin'])) {
            $query->where('pin', 'like', '%'.$filters['pin'].'%');
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('status_code', $filters['status']);
        }
        if (! empty($filters['source'])) {
            $query->where('ingest_source', $filters['source']);
        }

        $logs = $query->paginate(50)->withQueryString();

        return view('admin.biometric_logs.index', compact('logs', 'filters'));
    }
}
