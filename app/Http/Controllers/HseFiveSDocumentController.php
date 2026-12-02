<?php

namespace App\Http\Controllers;

use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Models\SafetyViolation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HseFiveSDocumentController extends Controller
{
    public function downloadInspectionEvidence(SafetyInspection $inspection): StreamedResponse
    {
        $user = Auth::user();
        abort_unless(
            $user && ($user->can('hse.view') || ($inspection->employee && Gate::allows('view', $inspection->employee))),
            403
        );
        abort_unless($inspection->evidence_path && Storage::disk('local')->exists($inspection->evidence_path), 404);

        return Storage::disk('local')->download(
            $inspection->evidence_path,
            $inspection->evidence_original_name ?: basename($inspection->evidence_path)
        );
    }

    public function downloadViolationEvidence(SafetyViolation $violation): StreamedResponse
    {
        $user = Auth::user();
        abort_unless(
            $user && ($user->can('hse.view') || Gate::allows('view', $violation->employee)),
            403
        );
        abort_unless($violation->evidence_path && Storage::disk('local')->exists($violation->evidence_path), 404);

        return Storage::disk('local')->download(
            $violation->evidence_path,
            $violation->evidence_original_name ?: basename($violation->evidence_path)
        );
    }

    public function downloadFiveSEvidence(FiveSAudit $audit): StreamedResponse
    {
        $user = Auth::user();
        abort_unless(
            $user && ($user->can('five-s.view') || ($audit->employee && Gate::allows('view', $audit->employee))),
            403
        );
        abort_unless($audit->evidence_path && Storage::disk('local')->exists($audit->evidence_path), 404);

        return Storage::disk('local')->download(
            $audit->evidence_path,
            $audit->evidence_original_name ?: basename($audit->evidence_path)
        );
    }
}
