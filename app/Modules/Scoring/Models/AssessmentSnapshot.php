<?php

namespace App\Modules\Scoring\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Scoring\Enums\CompletenessStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AssessmentSnapshot extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'assessment_result_id',
        'employee_id',
        'assessment_period_id',
        'calculation_run_id',
        'version_number',
        'formula_versions_json',
        'source_metrics_json',
        'indicator_breakdown_json',
        'weights_snapshot_json',
        'final_score_snapshot',
        'completeness_status',
        'snapshot_hash',
        'created_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'formula_versions_json' => 'array',
            'source_metrics_json' => 'array',
            'indicator_breakdown_json' => 'array',
            'weights_snapshot_json' => 'array',
            'final_score_snapshot' => 'decimal:4',
            'completeness_status' => CompletenessStatus::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Snapshot penilaian (assessment_snapshots) bersifat immutable dan tidak dapat diubah.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Snapshot penilaian (assessment_snapshots) bersifat immutable dan tidak dapat dihapus.');
        });
    }

    /**
     * Build the deterministic canonical SHA-256 hash for snapshot integrity verification.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function computeHash(array $payload): string
    {
        $normalized = self::sortRecursive($payload);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function verifyIntegrity(): bool
    {
        $expected = self::computeHash([
            'employee_id' => $this->employee_id,
            'assessment_period_id' => $this->assessment_period_id,
            'calculation_run_id' => $this->calculation_run_id,
            'version_number' => $this->version_number,
            'completeness_status' => $this->completeness_status->value,
            'final_score_snapshot' => $this->final_score_snapshot !== null ? number_format((float) $this->final_score_snapshot, 4, '.', '') : null,
            'weights_snapshot_json' => $this->weights_snapshot_json,
            'formula_versions_json' => $this->formula_versions_json,
            'source_metrics_json' => $this->source_metrics_json,
            'indicator_breakdown_json' => $this->indicator_breakdown_json,
        ]);

        return hash_equals($this->snapshot_hash, $expected);
    }

    /**
     * @param  mixed  $data
     * @return mixed
     */
    private static function sortRecursive(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $k => $v) {
            $data[$k] = self::sortRecursive($v);
        }

        return $data;
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(AssessmentResult::class, 'assessment_result_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
