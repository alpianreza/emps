<?php

namespace App\Http\Controllers;

use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeContract;
use App\Modules\Employee\Models\EmployeeDocument;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentController extends Controller
{
    public function downloadDocument(Employee $employee, EmployeeDocument $document): StreamedResponse
    {
        Gate::authorize('view', $employee);

        abort_if($document->employee_id !== $employee->id, 404);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404, 'Berkas dokumen tidak ditemukan.');

        return Storage::disk('local')->download($document->file_path, $document->original_filename);
    }

    public function downloadContract(Employee $employee, EmployeeContract $contract): StreamedResponse
    {
        Gate::authorize('view', $employee);

        abort_if($contract->employee_id !== $employee->id, 404);
        abort_if(! $contract->document_path || ! Storage::disk('local')->exists($contract->document_path), 404, 'Berkas kontrak tidak ditemukan.');

        $ext = pathinfo($contract->document_path, PATHINFO_EXTENSION) ?: 'pdf';
        $safeName = preg_replace('/[^A-Za-z0-9\-_]/', '_', $contract->contract_number).'.'.$ext;

        return Storage::disk('local')->download($contract->document_path, $safeName);
    }
}
