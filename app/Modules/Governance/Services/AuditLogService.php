<?php

namespace App\Modules\Governance\Services;

use App\Modules\Governance\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class AuditLogService
{
    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function record(
        string $action,
        Model|string $auditable,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $reason = null,
        ?string $approvalReference = null,
        ?int $userId = null,
    ): AuditLog {
        $auditableType = $auditable instanceof Model ? $auditable::class : $auditable;
        $auditableId = $auditable instanceof Model ? $auditable->getKey() : null;
        $request = request();

        return AuditLog::query()->create([
            'user_id' => $userId ?? Auth::id(),
            'auditable_type' => $auditableType,
            'auditable_id' => is_numeric($auditableId) ? (int) $auditableId : null,
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'approval_reference' => $approvalReference,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent() ? mb_substr((string) $request->userAgent(), 0, 500) : null,
        ]);
    }
}
