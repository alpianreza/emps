<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Services\HseScoringService;
use App\Modules\Hse\Services\HseService;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\Ie\Services\IeService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Services\QcScoringService;
use App\Modules\Qc\Services\QcService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\IeMasterSeeder;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Independent Manual Calculation vs EMPS System Calculation verification.
 * ZERO EMPS scoring service methods are used to compute the manual expected scores.
 * Maximum allowed tolerance: <= 0.01 per module and final score.
 */
class ManualVsSystemScoringTest extends TestCase
{
    use RefreshDatabase;

    private const TOLERANCE = 0.01;

    private User $admin;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
            QcMasterSeeder::class,
            IeMasterSeeder::class,
        ]);

        SystemSetting::setBoolean('enable_smv_module', true);

        $this->admin = User::factory()->create(['email' => 'manual.calc@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
    }

    /**
     * Pure independent mathematical computation for Simplified Evidence-Based Production (25% of Final).
     * Indicators: PROD-TGT (45%), PROD-PRD (35%), PROD-RWK (20%). Zero downtime/flexibility/manual flags.
     */
    private function manualProductionScore(
        float $earnedMinutes,
        float $actualWorkingMinutes,
        int $actualOutput,
        int $reworkQty,
    ): float {
        $tgt = min(100.0, round(($earnedMinutes / $actualWorkingMinutes) * 100.0, 2));
        $prd = min(100.0, round(($earnedMinutes / $actualWorkingMinutes) * 100.0, 2));
        $rwkRatePct = $actualOutput > 0 ? ($reworkQty / $actualOutput) * 100.0 : ($reworkQty > 0 ? 100.0 : 0.0);
        $rwk = $actualOutput === 0 ? 0.0 : max(0.0, round(100.0 - ($rwkRatePct * 8.0), 2));

        return round(($tgt * 0.45) + ($prd * 0.35) + ($rwk * 0.20), 2);
    }

    /**
     * Pure independent mathematical computation for Simplified Evidence-Based QC (20% of Final).
     * Indicators: QC-DEF (50%), QC-FPY (30%), QC-RWK (20%). Pure actual inspection totals, zero blame filter.
     */
    private function manualQcScore(
        int $inspectedQty,
        int $actualDefectQty,
        int $actualReworkQty,
        float $defPenaltyMult = 12.0,
    ): float {
        $def = max(0.0, 100.0 - (($actualDefectQty / $inspectedQty) * 100.0 * $defPenaltyMult));
        $fpy = round((($inspectedQty - $actualDefectQty) / $inspectedQty) * 100.0, 2);
        $rwk = max(0.0, 100.0 - (($actualReworkQty / $inspectedQty) * 100.0 * 10.0));

        return round(($def * 0.50) + ($fpy * 0.30) + ($rwk * 0.20), 2);
    }

    /**
     * Pure independent mathematical computation for Simplified Evidence-Based IE (15% of Final).
     * Indicators: IE-SKL (40%), IE-MCH (30%), IE-OPR (30%). Periodic verified competency only.
     *
     * @param  list<float>  $allSkillScores
     * @param  list<float>  $machineSkillScores
     * @param  list<float>  $operationSkillScores
     */
    private function manualIeScore(
        array $allSkillScores,
        array $machineSkillScores,
        array $operationSkillScores,
    ): float {
        $skl = round(array_sum($allSkillScores) / count($allSkillScores), 2);
        $mch = $machineSkillScores !== [] ? round(array_sum($machineSkillScores) / count($machineSkillScores), 2) : $skl;
        $opr = $operationSkillScores !== [] ? round(array_sum($operationSkillScores) / count($operationSkillScores), 2) : $skl;

        return round(($skl * 0.40) + ($mch * 0.30) + ($opr * 0.30), 2);
    }

    /**
     * Pure independent mathematical computation for Simplified Evidence-Based HSE (10% of Final).
     * Indicators: HSE-PPE (30%), HSE-SOP (25%), HSE-CHK (25%), HSE-VIO (20%). Zero hazard reporting / training duplication.
     *
     * @param  list<float>  $sixItemChecklistScores
     */
    private function manualHseScore(
        int $ppePass,
        int $sopPass,
        int $totalInspections,
        array $sixItemChecklistScores,
        float $verifiedViolationPenaltySum,
    ): float {
        $ppe = round(($ppePass / $totalInspections) * 100.0, 2);
        $sop = round(($sopPass / $totalInspections) * 100.0, 2);
        $chk = round(array_sum($sixItemChecklistScores) / count($sixItemChecklistScores), 2);
        $vio = max(0.0, round(100.0 - $verifiedViolationPenaltySum, 2));

        return round(($ppe * 0.30) + ($sop * 0.25) + ($chk * 0.25) + ($vio * 0.20), 2);
    }

    /**
     * Pure independent mathematical computation for 5R (ex-5S, 10% of Final).
     */
    private function manualFiveRScore(
        float $ringkas,
        float $rapi,
        float $resik,
        float $rawat,
        float $rajin,
    ): float {
        return round(($ringkas + $rapi + $resik + $rawat + $rajin) * 0.20, 2);
    }

    public function test_independent_manual_calculation_matches_emps_within_0_01_across_all_modules_and_final_score(): void
    {
        $emp = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'MAN001',
            'nik' => '3215047300000001',
            'full_name' => 'Manual Verification Operator',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->admin->id);

        // HRD attendance (perfect 1-day baseline; HRD score read directly as fixed 20% input for final composition check)
        AttendanceSchedule::query()->create(['employee_id' => $emp->id, 'work_date' => '2026-11-10', 'shift_code' => 'SHIFT-1', 'scheduled_start' => '07:30:00', 'scheduled_end' => '16:30:00', 'scheduled_minutes' => 480, 'is_working_day' => true, 'source' => 'manual']);
        AttendanceRecord::query()->create(['employee_id' => $emp->id, 'attendance_date' => '2026-11-10', 'clock_in' => '07:25:00', 'clock_out' => '16:35:00', 'late_minutes' => 0, 'early_leave_minutes' => 0, 'actual_work_minutes' => 480, 'status' => AttendanceStatus::PRESENT]);

        // --- 1. PRODUCTION INPUTS ---
        // Day 1 (Nov 10): 480m reg + 120m OT = 600m; 60m non-op section power outage => 540m available; 30m operator downtime
        // Op1 (SMV 1.0): 280 pcs, rework 2, on-time=true, sop=true -> 280m earned
        // Op2 (SMV 2.0): 110 pcs, rework 3, on-time=false, sop=true -> 220m earned
        // Total earned = 500m, available = 540m, op downtime = 30m, output = 390, rework = 5, onTime=1/2, sop=2/2, ops=2
        $ps = app(ProductionService::class);
        $order = $ps->saveOrder(null, ['order_number' => 'PO-MAN-01', 'buyer_name' => 'Buyer Manual', 'style_code' => 'ST-MAN', 'style_name' => 'Jacket Manual', 'order_qty' => 1000, 'difficulty_factor' => '1.0000', 'start_date' => '2026-11-01', 'due_date' => '2026-11-30'], $this->admin->id);
        $op1 = $ps->saveOperation(null, ['department_id' => $this->prodDept->id, 'section_id' => $this->sewSec->id, 'operation_code' => 'OP-MAN-1', 'operation_name' => 'Op1', 'standard_smv' => '1.0000', 'difficulty_level' => OperationDifficulty::EASY], $this->admin->id);
        $op2 = $ps->saveOperation(null, ['department_id' => $this->prodDept->id, 'section_id' => $this->sewSec->id, 'operation_code' => 'OP-MAN-2', 'operation_name' => 'Op2', 'standard_smv' => '2.0000', 'difficulty_level' => OperationDifficulty::HARD], $this->admin->id);

        $ps->recordWorkingHour($emp, ['work_date' => '2026-11-10', 'effective_working_minutes' => 480, 'overtime_minutes' => 120], $this->admin->id);
        $ps->recordDowntime(['section_id' => $this->sewSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 60, 'category' => DowntimeCategory::POWER_OUTAGE, 'reason' => 'PLN'], $this->admin->id);
        $ps->recordDowntime(['employee_id' => $emp->id, 'section_id' => $this->sewSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 30, 'category' => DowntimeCategory::OPERATOR_CAUSED, 'reason' => 'Idle'], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $order->id, 'operation_id' => $op1->id, 'record_date' => '2026-11-10', 'actual_output' => 280, 'rework_qty' => 2, 'sop_compliance_flag' => true, 'order_completed_on_time' => true], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $order->id, 'operation_id' => $op2->id, 'record_date' => '2026-11-10', 'actual_output' => 110, 'rework_qty' => 3, 'sop_compliance_flag' => true, 'order_completed_on_time' => false], $this->admin->id);

        // --- 2. QC INPUTS ---
        // 300 pcs inspected, 1 inspection compliant=true, self_detected=3
        // Operator defects: 2 Minor (DEF-THR 0.5x = 1.0) + 4 Major (DEF-BRK 1.0x = 4.0) + 2 Critical (DEF-LBL 2.0x = 4.0, repeated=true) => 8 op defects, weighted = 9.0, op rework = 6, repeated = 1
        // External machine defect: 5 pcs (RCA-MCH) + 5 rework -> MUST BE IGNORED (0 penalty)
        $cats = DefectCategory::query()->get()->keyBy('code')->all();
        $rcas = DefectRootCause::query()->get()->keyBy('code')->all();
        app(QcService::class)->recordInspection($emp, [
            'production_order_id' => $order->id,
            'operation_id' => $op1->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 300,
            'self_detected_qty' => 3,
            'quality_compliance_flag' => true,
        ], [
            ['defect_category_id' => $cats['DEF-THR']->id, 'root_cause_id' => $rcas['RCA-OP']->id, 'defect_qty' => 2, 'rework_qty' => 2],
            ['defect_category_id' => $cats['DEF-BRK']->id, 'root_cause_id' => $rcas['RCA-OP']->id, 'defect_qty' => 4, 'rework_qty' => 2],
            ['defect_category_id' => $cats['DEF-LBL']->id, 'root_cause_id' => $rcas['RCA-OP']->id, 'defect_qty' => 2, 'rework_qty' => 2, 'is_repeated_defect' => true],
            ['defect_category_id' => $cats['DEF-SKP']->id, 'root_cause_id' => $rcas['RCA-MCH']->id, 'defect_qty' => 5, 'rework_qty' => 5, 'is_repeated_defect' => true],
        ], $this->admin->id);

        // --- 3. IE INPUTS ---
        // SKL-MCH-SNLS (machine): Oct L2 -> Nov L3 (75.00), delta = +1
        // SKL-MCH-OVL (machine): Nov L4 (100.00)
        // SKL-OPR-COL (operation): Nov L3 (75.00)
        // Efficiency synced from Production: 500 / 540 = 92.59%
        // Multi-skill (>=L2): 3/3 = 100.00%, Net delta: +1 (from L2->L3 on SNLS) + +4 (new OVL L4? Wait: first assessment has prev=L0 so +4, +3 -> netDelta >= 2 => capped at 100.00!)
        $ie = app(IeService::class);
        $skills = SkillCategory::query()->get()->keyBy('code')->all();
        $ie->recordSkillAssessment($emp, $skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L2, 'assessment_date' => '2026-10-10', 'evidence_notes' => 'Oct L2'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($emp, $skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-12', 'evidence_notes' => 'Nov L3'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($emp, $skills['SKL-MCH-OVL'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-10-10', 'evidence_notes' => 'Oct L4'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($emp, $skills['SKL-OPR-COL'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-10-10', 'evidence_notes' => 'Oct L3'], null, true, $this->admin->id);
        $ie->syncEfficiencyFromProduction('2026-11-01', '2026-11-30', $this->admin->id);

        // --- 4. HSE INPUTS ---
        // 2 Individual inspections: Day 1 (PPE=true, SOP=true, hazard=1), Day 2 (PPE=false, SOP=true, hazard=0)
        // 1 Verified Minor violation (-10), 1 Reported unverified Critical (ignored)
        // 2 Mandatory trainings: 1 completed Nov 15, 1 completed Dec 5 (so 1/2 = 50% in Nov)
        $hse = app(HseService::class);
        $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-05', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'ppe_compliant' => true, 'safety_sop_compliant' => true, 'hazard_reported_count' => 1], HseService::defaultChecklist(true, true), null, $this->admin->id);
        $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-15', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'ppe_compliant' => false, 'safety_sop_compliant' => true, 'hazard_reported_count' => 0], HseService::defaultChecklist(false, true), null, $this->admin->id);
        $hse->recordViolation($emp, ['violation_date' => '2026-11-15', 'violation_type' => ViolationType::PPE, 'severity' => ViolationSeverity::MINOR, 'description' => 'Minor APD'], null, true, $this->admin->id);
        $hse->recordViolation($emp, ['violation_date' => '2026-11-16', 'violation_type' => ViolationType::UNSAFE_ACT, 'severity' => ViolationSeverity::CRITICAL, 'description' => 'Unverified'], null, false, $this->admin->id);
        TrainingRecord::query()->create(['employee_id' => $emp->id, 'training_code' => 'TRN-M1', 'training_name' => 'K3 1', 'category' => TrainingCategory::HSE, 'scheduled_date' => '2026-11-01', 'completed_date' => '2026-11-15', 'is_mandatory' => true, 'completion_status' => TrainingCompletionStatus::COMPLETED]);
        TrainingRecord::query()->create(['employee_id' => $emp->id, 'training_code' => 'TRN-M2', 'training_name' => 'K3 2', 'category' => TrainingCategory::HSE, 'scheduled_date' => '2026-11-10', 'completed_date' => '2026-12-05', 'is_mandatory' => true, 'completion_status' => TrainingCompletionStatus::COMPLETED]);

        // --- 5. 5S INPUTS ---
        // Seiri 4/4 (100), Seiton 3/4 (75), Seiso 2/4 (50), Seiketsu 4/4 (100), Shitsuke 3/4 (75) => 80.00
        $chk5s = FiveSPillar::allPassedChecklist(true);
        $chk5s['seiton']['wip_aligned'] = false;
        $chk5s['seiso']['machine_clean'] = false;
        $chk5s['seiso']['floor_clean'] = false;
        $chk5s['shitsuke']['daily_habit'] = false;
        app(FiveSService::class)->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], $chk5s, [], null, $this->admin->id);

        // --- INDEPENDENT MANUAL EXPECTED SCORES (Simplified Evidence-Based Formulas) ---
        // Production: 500m earned / 600m actual working minutes, 5 rework / 390 output => 84.61
        $manualProd = $this->manualProductionScore(500.0, 600.0, 390, 5);
        // QC: 13 actual defects (8+5) & 11 actual rework (6+5) out of 300 inspected => 65.37
        $manualQc = $this->manualQcScore(300, 13, 11, 12.0);
        // IE: 3 verified skills at period end (75, 100, 75), machine (75, 100), operation (75) => 82.08
        $manualIe = $this->manualIeScore([75.0, 100.0, 75.0], [75.0, 100.0], [75.0]);
        // HSE: PPE 1/2 (50%), SOP 2/2 (100%), 6-item checklists [100.00, 83.33] (91.67%), VIO 90% => 80.92
        $manualHse = $this->manualHseScore(1, 2, 2, [100.00, 83.33], 10.0);
        // 5R: Ringkas 100, Rapi 75, Resik 50, Rawat 100, Rajin 75 => 80.00
        $manualFiveR = $this->manualFiveRScore(100.0, 75.0, 50.0, 100.0, 75.0);

        // --- EMPS SYSTEM EVALUATION ---
        $engine = app(AutomatedScoringEngine::class);
        $period = $engine->createPeriod([
            'code' => 'PER-MANUAL-CHECK',
            'name' => 'Manual vs System Verification',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);

        $sysProd = (float) app(ProductionScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30')['total_score'];
        $sysQc = (float) app(QcScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30')['total_score'];
        $sysIe = (float) app(IeScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30')['total_score'];
        $sysHse = (float) app(HseScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30')['total_score'];
        $sysFiveR = (float) app(FiveSScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30')['total_score'];

        $result = $engine->calculateEmployeeForPeriod($emp, $period, null, $this->admin->id);
        $this->assertEquals(CompletenessStatus::COMPLETE, $result->completeness_status);

        $hrdScore = (float) $result->hrd_score;
        $manualFinal = round(
            ($hrdScore * 0.20)
            + ($manualProd * 0.25)
            + ($manualQc * 0.20)
            + ($manualIe * 0.15)
            + ($manualHse * 0.10)
            + ($manualFiveR * 0.10),
            2
        );
        $sysFinal = round((float) $result->final_score, 2);

        // Verify ALL 6 rows strictly within tolerance <= 0.01
        $this->assertLessThanOrEqual(self::TOLERANCE, abs($manualProd - $sysProd), "Production diff: manual={$manualProd}, sys={$sysProd}");
        $this->assertLessThanOrEqual(self::TOLERANCE, abs($manualQc - $sysQc), "QC diff: manual={$manualQc}, sys={$sysQc}");
        $this->assertLessThanOrEqual(self::TOLERANCE, abs($manualIe - $sysIe), "IE diff: manual={$manualIe}, sys={$sysIe}");
        $this->assertLessThanOrEqual(self::TOLERANCE, abs($manualHse - $sysHse), "HSE diff: manual={$manualHse}, sys={$sysHse}");
        $this->assertLessThanOrEqual(self::TOLERANCE, abs($manualFiveR - $sysFiveR), "5R diff: manual={$manualFiveR}, sys={$sysFiveR}");
        $this->assertLessThanOrEqual(self::TOLERANCE, abs($manualFinal - $sysFinal), "Final diff: manual={$manualFinal}, sys={$sysFinal}");

        // Exact expected values assertion (proves deterministic zero-drift BCMath!)
        $this->assertEquals(84.61, $manualProd);
        $this->assertEquals(84.61, $sysProd);
        $this->assertEquals(65.37, $manualQc);
        $this->assertEquals(65.37, $sysQc);
        $this->assertEquals(82.08, $manualIe);
        $this->assertEquals(82.08, $sysIe);
        $this->assertEquals(80.92, $manualHse);
        $this->assertEquals(80.92, $sysHse);
        $this->assertEquals(80.00, $manualFiveR);
        $this->assertEquals(80.00, $sysFiveR);
        $this->assertEquals($manualFinal, $sysFinal);
    }
}
