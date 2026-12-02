<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\EmployeeDocumentController;
use App\Http\Controllers\GovernanceEvidenceController;
use App\Http\Controllers\HrdDocumentController;
use App\Http\Controllers\HseFiveSDocumentController;
use App\Http\Controllers\IeDocumentController;
use App\Http\Controllers\ReportController;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Dashboard\Overview;
use App\Livewire\Employees\EmployeeIndex;
use App\Livewire\Employees\EmployeeProfile;
use App\Livewire\Employees\EmploymentHistoryIndex;
use App\Livewire\FiveS\FiveSAssessmentCenter;
use App\Livewire\Governance\AuditLogIndex;
use App\Livewire\Governance\CorrectionRequestCenter;
use App\Livewire\Governance\DataIntegrityCenter;
use App\Livewire\Governance\SystemSettingsCenter;
use App\Livewire\Historical\HistoricalPerformanceCenter;
use App\Livewire\Hrd\HrdAssessmentCenter;
use App\Livewire\Hse\HseAssessmentCenter;
use App\Livewire\Ie\IeAssessmentCenter;
use App\Livewire\Kpi\KpiManager;
use App\Livewire\Organization\OrganizationManager;
use App\Livewire\PermanentEmployment\PermanentRecommendationCenter;
use App\Livewire\Production\ProductionAssessmentCenter;
use App\Livewire\Qc\QcAssessmentCenter;
use App\Livewire\Ranking\EmployeeRankingCenter;
use App\Livewire\Reports\ReportsCenter;
use App\Livewire\Scoring\ScoringEngineCenter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('/', function () {
        $user = Auth::user();

        return $user && $user->isSelfServiceOnly()
            ? redirect()->route('my-profile')
            : redirect()->route('dashboard');
    })->name('home');

    Route::get('/dashboard', Overview::class)->name('dashboard');

    Route::get('/my-profile', EmployeeProfile::class)->name('my-profile');

    Route::get('/change-password', ChangePassword::class)->name('password.change');

    Route::get('/employees', EmployeeIndex::class)
        ->middleware('permission:employees.view-any')
        ->name('employees.index');

    Route::get('/employees/{employee}', EmployeeProfile::class)
        ->name('employees.show');

    Route::get('/employees/{employee}/documents/{document}/download', [EmployeeDocumentController::class, 'downloadDocument'])
        ->name('employees.documents.download');

    Route::get('/employees/{employee}/contracts/{contract}/download', [EmployeeDocumentController::class, 'downloadContract'])
        ->name('employees.contracts.download');

    Route::get('/employment-history', EmploymentHistoryIndex::class)
        ->middleware('permission:movements.view-any')
        ->name('employment-history.index');

    Route::get('/organization', OrganizationManager::class)
        ->middleware('permission:organization.view')
        ->name('organization.index');

    Route::get('/kpi', KpiManager::class)
        ->middleware('permission:kpi.view')
        ->name('kpi.index');

    Route::get('/hrd', HrdAssessmentCenter::class)
        ->middleware('permission:hrd.view')
        ->name('hrd.index');

    Route::get('/hrd/fingerprint-template', [HrdDocumentController::class, 'downloadFingerprintTemplate'])
        ->middleware('permission:hrd.view')
        ->name('hrd.fingerprint-template');

    Route::get('/hrd/leaves/{leave}/document', [HrdDocumentController::class, 'downloadLeaveDocument'])
        ->name('hrd.leaves.document');

    Route::get('/hrd/disciplinary/{record}/document', [HrdDocumentController::class, 'downloadDisciplinaryDocument'])
        ->name('hrd.disciplinary.document');

    Route::get('/production', ProductionAssessmentCenter::class)
        ->middleware('permission:production.view')
        ->name('production.index');

    Route::get('/qc', QcAssessmentCenter::class)
        ->middleware('permission:qc.view')
        ->name('qc.index');

    Route::get('/ie', IeAssessmentCenter::class)
        ->middleware('permission:ie.view')
        ->name('ie.index');

    Route::get('/ie/assessments/{assessment}/evidence', [IeDocumentController::class, 'downloadEvidence'])
        ->name('ie.assessments.evidence');

    Route::get('/hse', HseAssessmentCenter::class)
        ->middleware('permission:hse.view')
        ->name('hse.index');

    Route::get('/hse/inspections/{inspection}/evidence', [HseFiveSDocumentController::class, 'downloadInspectionEvidence'])
        ->name('hse.inspections.evidence');

    Route::get('/hse/violations/{violation}/evidence', [HseFiveSDocumentController::class, 'downloadViolationEvidence'])
        ->name('hse.violations.evidence');

    Route::get('/five-s', FiveSAssessmentCenter::class)
        ->middleware('permission:five-s.view')
        ->name('five-s.index');

    Route::get('/five-s/audits/{audit}/evidence', [HseFiveSDocumentController::class, 'downloadFiveSEvidence'])
        ->name('five-s.audits.evidence');

    Route::get('/scoring', ScoringEngineCenter::class)
        ->middleware('permission:scoring.view')
        ->name('scoring.index');

    Route::get('/historical-performance', HistoricalPerformanceCenter::class)
        ->middleware('permission:scoring.view')
        ->name('historical.index');

    Route::get('/permanent-recommendations', PermanentRecommendationCenter::class)
        ->middleware('permission:kartap.view')
        ->name('permanent-recommendations.index');

    Route::get('/ranking', EmployeeRankingCenter::class)
        ->middleware('permission:ranking.view')
        ->name('ranking.index');

    Route::get('/reports', ReportsCenter::class)
        ->middleware('permission:reports.view')
        ->name('reports.index');

    Route::get('/reports/employee-dossier/{employee}/pdf', [ReportController::class, 'employeeDossierPdf'])
        ->name('reports.employee-dossier.pdf');

    Route::middleware('permission:reports.export')->group(function (): void {
        Route::get('/reports/period-scoring/{format}', [ReportController::class, 'periodScoring'])
            ->whereIn('format', ['pdf', 'xlsx'])
            ->name('reports.period-scoring');

        Route::get('/reports/permanent-recommendations/{format}', [ReportController::class, 'permanentRecommendations'])
            ->whereIn('format', ['pdf', 'xlsx'])
            ->name('reports.permanent-recommendations');

        Route::get('/reports/employee-ranking/{format}', [ReportController::class, 'employeeRanking'])
            ->whereIn('format', ['pdf', 'xlsx'])
            ->name('reports.employee-ranking');

        Route::get('/reports/historical-performance/{format}', [ReportController::class, 'historicalPerformance'])
            ->whereIn('format', ['pdf', 'xlsx'])
            ->name('reports.historical-performance');

        Route::get('/reports/hrd-summary/xlsx', [ReportController::class, 'hrdSummaryExcel'])
            ->name('reports.hrd-summary.xlsx');

        Route::get('/reports/production-smv/xlsx', [ReportController::class, 'productionSmvExcel'])
            ->name('reports.production-smv.xlsx');

        Route::get('/reports/qc-defect-attribution/xlsx', [ReportController::class, 'qcDefectExcel'])
            ->name('reports.qc-defect.xlsx');

        Route::get('/reports/ie-hse-fives/xlsx', [ReportController::class, 'ieSkillHseFiveSExcel'])
            ->name('reports.ie-hse-fives.xlsx');
    });

    Route::get('/corrections', CorrectionRequestCenter::class)
        ->name('corrections.index');

    Route::get('/governance/evidence/{attachment}/download', [GovernanceEvidenceController::class, 'download'])
        ->name('governance.evidence.download');

    Route::get('/anomalies', DataIntegrityCenter::class)
        ->middleware('permission:anomalies.view')
        ->name('anomalies.index');

    Route::get('/audit-logs', AuditLogIndex::class)
        ->middleware('permission:audit-logs.view')
        ->name('audit-logs.index');

    Route::get('/settings', SystemSettingsCenter::class)
        ->middleware('permission:settings.manage')
        ->name('settings.index');
});
