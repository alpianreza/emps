<?php

namespace App\Modules\Scoring\Services;

use App\Modules\Scoring\Enums\PeriodStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Prevents inserting or directly mutating operational source records whose date
 * falls within a LOCKED AssessmentPeriod. Legitimate changes must go through
 * Super Admin unlock + Correction Request workflow.
 */
class PeriodLockGuard
{
    public function assertDateNotLocked(CarbonInterface|string $date, string $field = 'date'): void
    {
        $dateStr = $date instanceof CarbonInterface
            ? $date->toDateString()
            : Carbon::parse($date)->toDateString();

        $lockedPeriod = AssessmentPeriod::query()
            ->where('status', PeriodStatus::LOCKED->value)
            ->whereDate('start_date', '<=', $dateStr)
            ->whereDate('end_date', '>=', $dateStr)
            ->first();

        if ($lockedPeriod !== null) {
            throw ValidationException::withMessages([
                $field => "Periode penilaian {$lockedPeriod->code} berstatus terkunci (LOCKED). Perubahan atau pencatatan data pada tanggal {$dateStr} diblokir; gunakan mekanisme Correction Request setelah periode dibuka resmi.",
            ]);
        }
    }
}
