<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceAbsenceReflectionRequest extends Model
{
    protected $fillable = [
        'attendance_id',
        'submitted_by',
        'reflection',
        'status',
        'hr_reviewed_by',
        'hr_reviewed_at',
        'hr_decision_reason',
        'admin_reviewed_by',
        'admin_reviewed_at',
        'admin_decision_reason',
    ];

    protected $casts = [
        'hr_reviewed_at' => 'datetime',
        'admin_reviewed_at' => 'datetime',
    ];

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function hrReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_reviewed_by');
    }

    public function adminReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_reviewed_by');
    }
}
