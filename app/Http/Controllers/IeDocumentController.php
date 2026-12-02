<?php

namespace App\Http\Controllers;

use App\Modules\Ie\Models\SkillAssessment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IeDocumentController extends Controller
{
    public function downloadEvidence(SkillAssessment $assessment): StreamedResponse
    {
        $user = Auth::user();
        abort_unless(
            $user && ($user->can('ie.view') || Gate::allows('view', $assessment->employee)),
            403
        );

        abort_unless($assessment->evidence_path && Storage::disk('local')->exists($assessment->evidence_path), 404);

        return Storage::disk('local')->download(
            $assessment->evidence_path,
            $assessment->evidence_original_name ?: basename($assessment->evidence_path)
        );
    }
}
