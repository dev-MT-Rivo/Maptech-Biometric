<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BiometricLog extends Model
{
    protected $fillable = [
        'biometric_device_id',
        'employee_id',
        'ingest_source',
        'source_reference',
        'pin',
        'occurred_at',
        'verification_code',
        'status_code',
        'work_code',
        'reserved',
        'raw_line',
        'raw_payload',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'raw_payload' => 'array',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'biometric_device_id');
    }

    public function getInterpretedStatusAttribute(): string
    {
        return match ((string) $this->status_code) {
            '0' => 'Check In',
            '1' => 'Check Out',
            '2' => 'Break Out',
            '3' => 'Break In',
            '4' => 'Overtime In',
            '5' => 'Overtime Out',
            default => filled($this->status_code) ? 'Other ('.$this->status_code.')' : 'Unknown',
        };
    }

    public function getIngestSourceLabelAttribute(): string
    {
        return match ($this->ingest_source) {
            'dat_import' => 'DAT Upload',
            'adms_push' => 'Device Push',
            'device_pull' => 'Device Pull',
            'webhook' => 'Webhook',
            default => ucfirst(str_replace('_', ' ', $this->ingest_source)),
        };
    }
}
