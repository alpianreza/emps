<?php

namespace App\Modules\FiveS\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class FiveSAudit extends Model
{
    protected $table = 'five_s_audits';

    protected $fillable = [
        'auditor_id',
        'audit_date',
        'work_location_id',
        'department_id',
        'section_id',
        'employee_id',
        'attribution_scope',
        'seiri_score',
        'seiton_score',
        'seiso_score',
        'seiketsu_score',
        'shitsuke_score',
        'total_score',
        'checklist_json',
        'evidence_path',
        'evidence_original_name',
        'findings_summary',
        'corrective_action',
        'status',
        'is_locked',
    ];

    protected function casts(): array
    {
        return [
            'audit_date' => 'date',
            'attribution_scope' => AttributionScope::class,
            'seiri_score' => 'decimal:2',
            'seiton_score' => 'decimal:2',
            'seiso_score' => 'decimal:2',
            'seiketsu_score' => 'decimal:2',
            'shitsuke_score' => 'decimal:2',
            'total_score' => 'decimal:2',
            'checklist_json' => 'array',
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $audit): void {
            if ($audit->getOriginal('is_locked') === true) {
                throw new LogicException('Catatan audit 5S pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.');
            }

            if ($audit->getOriginal('evidence_path') !== null && ($audit->isDirty('evidence_path') || $audit->isDirty('evidence_original_name'))) {
                throw new LogicException('Bukti audit 5S (evidence) bersifat immutable dan tidak dapat dihapus atau diganti.');
            }

            $immutableCols = [
                'employee_id',
                'attribution_scope',
                'audit_date',
                'seiri_score',
                'seiton_score',
                'seiso_score',
                'seiketsu_score',
                'shitsuke_score',
                'total_score',
                'checklist_json',
            ];

            foreach ($immutableCols as $col) {
                if ($audit->isDirty($col)) {
                    throw new LogicException("Kolom histori '{$col}' pada five_s_audits bersifat immutable dan tidak dapat diubah.");
                }
            }
        });

        static::deleting(static function (): void {
            throw new LogicException('Catatan audit 5S (five_s_audits) bersifat immutable dan tidak dapat dihapus.');
        });
    }

    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(AuditFinding::class, 'five_s_audit_id');
    }
}
