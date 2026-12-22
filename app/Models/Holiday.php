<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property \Illuminate\Support\Carbon $date
 * @property string $type
 */
class Holiday extends Model
{
    public const TYPE_REGULAR = 'regular';

    public const TYPE_SPECIAL_NON_WORKING = 'special_non_working';

    public const STATUS_REGULAR = 'Regular Holiday';

    public const STATUS_SPECIAL_NON_WORKING = 'Special Non-Working Holiday';

    public const TYPES = [
        self::TYPE_REGULAR,
        self::TYPE_SPECIAL_NON_WORKING,
    ];

    public const ATTENDANCE_STATUSES = [
        self::STATUS_REGULAR,
        self::STATUS_SPECIAL_NON_WORKING,
    ];

    protected $fillable = ['name', 'date', 'type', 'description'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
        ];
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            self::TYPE_REGULAR => self::STATUS_REGULAR,
            self::TYPE_SPECIAL_NON_WORKING => self::STATUS_SPECIAL_NON_WORKING,
            default => $this->type,
        };
    }

    public function attendanceStatus(): string
    {
        return match ($this->type) {
            self::TYPE_REGULAR => self::STATUS_REGULAR,
            self::TYPE_SPECIAL_NON_WORKING => self::STATUS_SPECIAL_NON_WORKING,
        };
    }

    public static function isAttendanceStatus(?string $status): bool
    {
        return \in_array($status, self::ATTENDANCE_STATUSES, true);
    }
}
