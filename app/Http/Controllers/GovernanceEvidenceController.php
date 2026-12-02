<?php

namespace App\Http\Controllers;

use App\Modules\Governance\Models\CorrectionRequest;
use App\Modules\Governance\Models\EvidenceAttachment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GovernanceEvidenceController extends Controller
{
    public function download(EvidenceAttachment $attachment): StreamedResponse
    {
        $user = Auth::user();
        abort_unless($user !== null, 403);

        $canViewAny = $user->can('corrections.view-any') || $user->can('corrections.approve');
        $isOwner = false;

        if ($attachment->attachable_type === CorrectionRequest::class) {
            $req = CorrectionRequest::query()->find($attachment->attachable_id);
            $isOwner = $req && (int) $req->requested_by === (int) $user->id;
        }

        abort_unless($canViewAny || $isOwner, 403, 'Anda tidak memiliki izin mengunduh bukti lampiran ini.');
        abort_unless(Storage::disk('local')->exists($attachment->file_path), 404, 'Berkas bukti tidak ditemukan pada penyimpanan privat.');

        return Storage::disk('local')->download($attachment->file_path, $attachment->original_filename);
    }
}
