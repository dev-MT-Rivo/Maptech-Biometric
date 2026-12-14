<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Models\BiometricLog;
use Illuminate\Support\Facades\Artisan;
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
        $pushDevices = BiometricDevice::query()
            ->where('sync_mode', 'push')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'serial_number']);

        return view('admin.biometric_logs.index', compact('logs', 'filters', 'pushDevices'));
    }

    public function replay(Request $request)
    {
        $validated = $request->validate([
            'device_id' => ['required', 'integer', 'exists:biometric_devices,id'],
            'replay_from' => ['required', 'date_format:Y-m-d'],
            'replay_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:replay_from'],
        ]);

        $device = BiometricDevice::query()
            ->whereKey($validated['device_id'])
            ->where('sync_mode', 'push')
            ->where('is_active', true)
            ->first();

        if (! $device) {
            return back()->withErrors([
                'replay' => 'Select an active push-mode biometric device.',
            ])->withInput();
        }

        $exitCode = Artisan::call('biometric:replay-attendance', [
            'device' => $device->id,
            'from' => $validated['replay_from'],
            'to' => $validated['replay_to'],
        ]);
        $output = trim(Artisan::output());

        if ($exitCode !== 0) {
            return back()->withErrors([
                'replay' => $output ?: 'The historical attendance request could not be queued.',
            ])->withInput();
        }

        return back()->with('success', $output ?: 'Historical attendance request queued.');
    }
}
