<?php

namespace App\Modules\FiveS\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Enums\FindingStatus;
use App\Modules\FiveS\Enums\FiveSPillar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AuditFinding extends Model
{
    protected $fillable = [
        'five_s_audit_id',
        'employee_id',
        'pillar',
        'finding_description',
        'corrective_action',
        'due_date',
        'closed_at',
        'closed_by',
        'evidence_path',
        'evidence_original_name',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'pillar' => FiveSPillar::class,
            'due_date' => 'date',
            'closed_at' => 'datetime',
            'status' => FindingStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Temuan audit 5R (audit_findings) bersifat immutable; ubah status menjadi Selesai atau Dibatalkan.');
        });
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(FiveSAudit::class, 'five_s_audit_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
