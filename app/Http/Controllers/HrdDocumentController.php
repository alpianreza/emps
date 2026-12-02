<?php

namespace App\Http\Controllers;

use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\LeaveRecord;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HrdDocumentController extends Controller
{
    public function downloadFingerprintTemplate(): Response
    {
        abort_unless(Auth::user()?->can('hrd.view'), 403);

        $csv = implode("\n", [
            'employee_code,date,clock_in,clock_out,device_id',
            'YHS12345,2026-11-30,07:24,16:33,FP-PLANT1-GATE-A',
            'YHS10103,2026-11-30,07:45,16:30,FP-PLANT1-GATE-A',
            'YHS10106,2026-11-30,,,FP-PLANT1-GATE-A',
        ])."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="template_fingerprint_epms.csv"',
        ]);
    }

    public function downloadLeaveDocument(LeaveRecord $leave): StreamedResponse
    {
        Gate::authorize('view', $leave->employee);

        abort_if(! $leave->document_path || ! Storage::disk('local')->exists($leave->document_path), 404, 'Berkas surat cuti/dokter tidak ditemukan.');

        $ext = pathinfo($leave->document_path, PATHINFO_EXTENSION) ?: 'pdf';

        return Storage::disk('local')->download(
            $leave->document_path,
            "cuti_{$leave->employee->employee_code}_{$leave->start_date->format('Ymd')}.{$ext}"
        );
    }

    public function downloadDisciplinaryDocument(DisciplinaryRecord $record): StreamedResponse
    {
        Gate::authorize('view', $record->employee);

        abort_if(! $record->document_path || ! Storage::disk('local')->exists($record->document_path), 404, 'Berkas surat disiplin tidak ditemukan.');

        $ext = pathinfo($record->document_path, PATHINFO_EXTENSION) ?: 'pdf';
        $safeNo = preg_replace('/[^A-Za-z0-9\-_]/', '_', $record->letter_number);

        return Storage::disk('local')->download($record->document_path, "{$safeNo}.{$ext}");
    }
}
