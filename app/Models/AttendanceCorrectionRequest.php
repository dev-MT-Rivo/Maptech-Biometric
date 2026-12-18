<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceCorrectionRequest extends Model
{
    protected $fillable = [
        'attendance_id',
        'requested_by',
        'time_field',
        'requested_time',
        'check_out_date',
        'reason',
        'status',
        'reviewed_by',
        'reviewed_at',
        'decision_reason',
    ];

    protected $casts = [
        'requested_time' => 'datetime:H:i:s',
        'check_out_date' => 'date',
        'reviewed_at' => 'datetime',
    ];

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
