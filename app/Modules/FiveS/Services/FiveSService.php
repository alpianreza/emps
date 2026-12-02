<?php

namespace App\Modules\FiveS\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Enums\FindingStatus;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Models\AuditFinding;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Scoring\Services\PeriodLockGuard;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FiveSService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly ?PeriodLockGuard $periodLockGuard = null,
    ) {}

    /**
     * Record a 5S Audit with strict validation of all 5 pillars × 4 checklist criteria (20 items)
     * and strict Individual vs Area-Only attribution guard.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array<string, bool>>  $checklist
     * @param  list<array<string, mixed>>  $findings
     */
    public function recordAudit(
        array $data,
        array $checklist = [],
        array $findings = [],
        ?UploadedFile $evidenceFile = null,
        ?int $actorId = null,
    ): FiveSAudit {
        $actorId ??= Auth::id();
        $date = Carbon::parse($data['audit_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'audit_date');

        $scope = $data['attribution_scope'] instanceof AttributionScope
            ? $data['attribution_scope']
            : AttributionScope::from((string) ($data['attribution_scope'] ?? AttributionScope::AREA_ONLY->value));

        $employee = null;
        if ($scope === AttributionScope::INDIVIDUAL) {
            if (empty($data['employee_id'])) {
                throw ValidationException::withMessages([
                    'employee_id' => 'Karyawan wajib dipilih untuk audit 5R dengan atribusi individu.',
                ]);
            }
            $employee = Employee::query()->find((int) $data['employee_id']);
            if (! $employee) {
                throw ValidationException::withMessages([
                    'employee_id' => 'Karyawan tidak ditemukan.',
                ]);
            }
            if (! empty($data['department_id']) && (int) $data['department_id'] !== (int) $employee->department_id) {
                throw ValidationException::withMessages([
                    'department_id' => 'Departemen audit 5R tidak sesuai dengan departemen karyawan.',
                ]);
            }
            if (! empty($data['section_id']) && $employee->section_id !== null && (int) $data['section_id'] !== (int) $employee->section_id) {
                throw ValidationException::withMessages([
                    'section_id' => 'Section audit 5R tidak sesuai dengan section karyawan.',
                ]);
            }
            if (FiveSAudit::query()
                ->where('employee_id', $employee->id)
                ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
                ->whereDate('audit_date', $date)
                ->exists()) {
                throw ValidationException::withMessages([
                    'audit_date' => 'Audit 5R individu untuk karyawan ini pada tanggal yang sama sudah tercatat (duplikasi ditolak).',
                ]);
            }
        } elseif (! empty($data['employee_id'])) {
            throw ValidationException::withMessages([
                'employee_id' => 'Audit 5R dengan atribusi area_only tidak boleh mengikat employee_id individu.',
            ]);
        }

        // Strict P2 validation: ALL 5 pillars & 20 items MUST be explicitly supplied as booleans (never default to true!)
        $checklistErrors = FiveSPillar::validateChecklistCompleteness($checklist);
        if ($checklistErrors !== []) {
            throw ValidationException::withMessages([
                'checklist' => $checklistErrors,
            ]);
        }

        // Compute objective pillar scores strictly from validated 4 checklist criteria per pillar (bcmath)
        $normalizedChecklist = [];
        $pillarScores = [];
        $pillarSum = '0.0000';

        foreach (FiveSPillar::cases() as $pillar) {
            $items = array_keys($pillar->checklistItems());
            $passed = 0;
            $normalizedChecklist[$pillar->value] = [];

            foreach ($items as $itemKey) {
                $val = $checklist[$pillar->value][$itemKey] === true;
                $normalizedChecklist[$pillar->value][$itemKey] = $val;
                if ($val) {
                    $passed++;
                }
            }

            $score = bcadd(bcdiv(bcmul((string) $passed, '100', 6), (string) count($items), 6), '0.005', 2);
            $pillarScores[$pillar->value] = $score;
            $pillarSum = bcadd($pillarSum, $score, 4);
        }

        $totalScore = bcadd(bcdiv($pillarSum, '5', 6), '0.005', 2);

        return DB::transaction(function () use ($data, $date, $scope, $employee, $normalizedChecklist, $pillarScores, $totalScore, $findings, $evidenceFile, $actorId): FiveSAudit {

            $evidencePath = null;
            $evidenceOriginal = null;
            if ($evidenceFile) {
                $folder = $employee ? "five-s-evidence/{$employee->employee_code}" : 'five-s-evidence/area';
                $evidencePath = $evidenceFile->store($folder, 'local');
                $evidenceOriginal = $evidenceFile->getClientOriginalName();
            }

            $audit = FiveSAudit::query()->create([
                'auditor_id' => $actorId,
                'audit_date' => $date,
                'work_location_id' => (int) ($data['work_location_id'] ?? $employee?->work_location_id),
                'department_id' => (int) ($data['department_id'] ?? $employee?->department_id),
                'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : $employee?->section_id,
                'employee_id' => $scope === AttributionScope::INDIVIDUAL ? $employee?->id : null,
                'attribution_scope' => $scope,
                'seiri_score' => $pillarScores['seiri'],
                'seiton_score' => $pillarScores['seiton'],
                'seiso_score' => $pillarScores['seiso'],
                'seiketsu_score' => $pillarScores['seiketsu'],
                'shitsuke_score' => $pillarScores['shitsuke'],
                'total_score' => $totalScore,
                'checklist_json' => $normalizedChecklist,
                'evidence_path' => $evidencePath,
                'evidence_original_name' => $evidenceOriginal,
                'findings_summary' => $data['findings_summary'] ?? null,
                'corrective_action' => $data['corrective_action'] ?? null,
                'status' => $findings !== [] ? 'open' : 'closed',
                'is_locked' => false,
            ]);

            foreach ($findings as $f) {
                if (empty($f['finding_description'])) {
                    continue;
                }

                $pillar = $f['pillar'] instanceof FiveSPillar
                    ? $f['pillar']
                    : FiveSPillar::from((string) $f['pillar']);

                AuditFinding::query()->create([
                    'five_s_audit_id' => $audit->id,
                    'employee_id' => $scope === AttributionScope::INDIVIDUAL ? $employee?->id : null,
                    'pillar' => $pillar,
                    'finding_description' => trim((string) $f['finding_description']),
                    'corrective_action' => trim((string) ($f['corrective_action'] ?? 'Tindak lanjut perbaikan 5S sesuai standar.')),
                    'due_date' => ! empty($f['due_date']) ? Carbon::parse($f['due_date'])->toDateString() : null,
                    'status' => FindingStatus::OPEN,
                ]);
            }

            $this->auditLogService->record(
                action: 'five_s_audit_recorded',
                auditable: $audit,
                newValues: [
                    'attribution_scope' => $scope->value,
                    'employee_id' => $audit->employee_id,
                    'audit_date' => $date,
                    'total_score' => $totalScore,
                    'pillars' => $pillarScores,
                    'findings_count' => count($findings),
                ],
                reason: $data['findings_summary'] ?? 'Pencatatan hasil audit 5S berbasis checklist objektif',
                userId: $actorId,
            );

            return $audit->load(['employee', 'department', 'section', 'workLocation', 'findings']);
        });
    }

    public function updateFindingStatus(
        AuditFinding $finding,
        FindingStatus $newStatus,
        string $notes,
        ?int $actorId = null,
    ): AuditFinding {
        $actorId ??= Auth::id();
        if ($finding->audit) {
            if ($finding->audit->is_locked) {
                throw ValidationException::withMessages([
                    'status' => 'Temuan audit 5S pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.',
                ]);
            }
            ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($finding->audit->audit_date, 'status');
        }

        return DB::transaction(function () use ($finding, $newStatus, $notes, $actorId): AuditFinding {
            $oldStatus = $finding->status->value;

            $finding->update([
                'status' => $newStatus,
                'closed_at' => in_array($newStatus, [FindingStatus::CLOSED, FindingStatus::DISMISSED], true) ? now() : null,
                'closed_by' => in_array($newStatus, [FindingStatus::CLOSED, FindingStatus::DISMISSED], true) ? $actorId : null,
                'corrective_action' => $notes !== '' ? trim($notes) : $finding->corrective_action,
            ]);

            $this->auditLogService->record(
                action: 'five_s_finding_updated',
                auditable: $finding,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => $newStatus->value, 'corrective_action' => $finding->corrective_action],
                reason: $notes !== '' ? $notes : "Pembaruan status temuan 5S ke {$newStatus->label()}",
                userId: $actorId,
            );

            return $finding->fresh(['audit', 'employee', 'closedByUser']);
        });
    }
}
