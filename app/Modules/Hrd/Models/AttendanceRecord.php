<?php

namespace App\Modules\Hrd\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\AttendanceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AttendanceRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'attendance_date',
        'clock_in',
        'clock_out',
        'late_minutes',
        'early_leave_minutes',
        'actual_work_minutes',
        'status',
        'fingerprint_device_id',
        'source',
        'raw_payload',
        'is_locked',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'late_minutes' => 'integer',
            'early_leave_minutes' => 'integer',
            'actual_work_minutes' => 'integer',
            'status' => AttendanceStatus::class,
            'raw_payload' => 'array',
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $record): void {
            if ($record->getOriginal('is_locked') === true) {
                throw new LogicException('Catatan absensi pada periode terkunci tidak dapat diubah langsung; gunakan mekanisme Correction Request.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Catatan absensi (attendance_records) bersifat immutable dan tidak dapat dihapus langsung.');
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recordedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
