<?php

namespace App\Livewire\Kpi;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

class KpiManager extends Component
{
    public string $profileSearch = '';

    public bool $showExtraTemplates = false;

    public ?int $selectedProfileId = null;

    public string $sourceFilter = '';

    public bool $showArchivedIndicators = false;

    // Profile Modal
    public bool $showProfileModal = false;

    public ?int $editingProfileId = null;

    public string $prof_code = '';

    public string $prof_name = '';

    public string $prof_department_id = '';

    public string $prof_section_id = '';

    public string $prof_position_id = '';

    public string $prof_job_family = 'sewing';

    public string $prof_effective_date = '';

    public string $prof_description = '';

    public bool $prof_is_active = true;

    public string $prof_reason = '';

    // Weight Configuration Modal
    public bool $showWeightModal = false;

    /** @var array<string, array{weight_pct: string, is_required: bool}> */
    public array $weightInputs = [];

    public string $weight_effective_date = '';

    public string $weight_change_notes = '';

    // Weight History Drawer
    public bool $showWeightHistoryDrawer = false;

    // Indicator Modal (Create / Edit Metadata)
    public bool $showIndicatorModal = false;

    public ?int $editingIndicatorId = null;

    public string $ind_source_module = 'production';

    public string $ind_code = '';

    public string $ind_name = '';

    public string $ind_description = '';

    public string $ind_data_source = '';

    public string $ind_weight_pct = '20.00';

    public string $ind_min_score = '0.00';

    public string $ind_max_score = '100.00';

    public string $ind_applicable_position_id = '';

    public string $ind_effective_date = '';

    public bool $ind_is_active = true;

    public string $ind_update_reason = '';

    // Initial Formula fields (on indicator create)
    public string $ind_formula_type = 'percentage';

    public string $ind_formula_expression = '';

    public string $ind_parameters_json = '{}';

    // Publish New Formula Version Modal
    public bool $showFormulaModal = false;

    public bool $showAdvancedFormula = false;

    public ?int $formulaIndicatorId = null;

    public string $formulaIndicatorCode = '';

    public string $formulaIndicatorLabel = '';

    public string $formulaIndicatorDescription = '';

    public string $new_formula_type = 'percentage';

    public string $new_formula_expression = '';

    public string $new_parameters_json = '{}';

    public string $new_formula_effective_date = '';

    public string $new_formula_change_notes = '';

    // Visual No-Code Rule Builder Fields (synced cleanly to expression + JSON)
    public string $rule_cap_max = '100';

    public string $rule_target_min = '';

    public string $rule_penalty_multiplier = '12';

    public string $rule_grace_minutes = '5';

    public string $rule_sp1_penalty = '15';

    public string $rule_sp2_penalty = '30';

    public string $rule_sp3_penalty = '50';

    public string $rule_minor_penalty = '10';

    public string $rule_major_penalty = '25';

    public string $rule_critical_penalty = '50';

    public string $rule_sla_minutes = '30';

    public string $rule_penalty_per_case = '10';

    public string $rule_consistency_threshold = '95';

    // Indicator Modal Advanced Toggle
    public bool $showAdvancedIndicatorFormula = false;

    // Formula Version History Drawer
    public ?int $historyIndicatorId = null;

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('kpi.view'), 403);

        $preferred = AssessmentProfile::query()->where('code', 'KPI-SEWING')->first()
            ?? AssessmentProfile::query()->orderBy('code')->first();
        $this->selectedProfileId = $preferred?->id;
    }

    public function applyWeightPreset(string $preset): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);

        $presets = [
            'production' => [
                'hrd' => ['weight_pct' => '20.00', 'is_required' => true],
                'production' => ['weight_pct' => '25.00', 'is_required' => true],
                'qc' => ['weight_pct' => '20.00', 'is_required' => true],
                'ie' => ['weight_pct' => '15.00', 'is_required' => true],
                'hse' => ['weight_pct' => '10.00', 'is_required' => true],
                'five_s' => ['weight_pct' => '10.00', 'is_required' => true],
            ],
            'support' => [
                'hrd' => ['weight_pct' => '25.00', 'is_required' => true],
                'production' => ['weight_pct' => '35.00', 'is_required' => true],
                'qc' => ['weight_pct' => '15.00', 'is_required' => true],
                'ie' => ['weight_pct' => '5.00', 'is_required' => true],
                'hse' => ['weight_pct' => '10.00', 'is_required' => true],
                'five_s' => ['weight_pct' => '10.00', 'is_required' => true],
            ],
            'non_production' => [
                'hrd' => ['weight_pct' => '30.00', 'is_required' => true],
                'production' => ['weight_pct' => '40.00', 'is_required' => true],
                'qc' => ['weight_pct' => '10.00', 'is_required' => true],
                'ie' => ['weight_pct' => '0.00', 'is_required' => false],
                'hse' => ['weight_pct' => '10.00', 'is_required' => true],
                'five_s' => ['weight_pct' => '10.00', 'is_required' => true],
            ],
        ];

        if (isset($presets[$preset])) {
            $this->weightInputs = $presets[$preset];
        }
    }

    public static function formatPct(float|int|string $value): string
    {
        $formatted = number_format((float) $value, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    public static function humanizeDataSource(string $raw): string
    {
        $map = [
            'attendance_records + leave_records' => 'Log Fingerprint & Data Cuti/Sakit Resmi',
            'attendance_records + attendance_schedules' => 'Log Fingerprint & Jadwal Shift',
            'attendance_records + working_hours' => 'Log Fingerprint & Jam Kerja Efektif',
            'attendance_records' => 'Rekap Absensi Fingerprint',
            'disciplinary_records (status=active)' => 'Catatan Surat Peringatan (SP Aktif)',
            'disciplinary_records' => 'Catatan Disiplin & Peraturan Perusahaan',
            'training_records (category=hse)' => 'Catatan Pelatihan K3 / HSE (Arsip Lama)',
            'training_records' => 'Catatan Pelatihan Wajib Karyawan',
            'employee_documents' => 'Kelengkapan Berkas Master Karyawan',
            'employee_contracts + employee_documents' => 'Arsip Kontrak PKWT/PKWTT & Dokumen',
            'line_production_records + attendance_records' => 'Output Harian Line & Absensi Hadir (Non-SMV)',
            'line_qc_inspections + attendance_records' => 'Inspeksi QC Harian Line & Absensi Hadir',
            'production_records + production_targets' => 'Laporan Output & Target Harian',
            'production_records + working_hours + downtime_records' => 'Laporan Output & Jam Kerja (Arsip Lama + Downtime)',
            'production_records + working_hours' => 'Laporan Output & Jam Kerja Aktual',
            'production_records.sop_compliance_flag' => 'Checklist Kepatuhan SOP Harian (Arsip Lama)',
            'production_records' => 'Laporan Output Produksi Harian',
            'qc_inspections + defect_records (root_cause=operator)' => 'Inspeksi QC & Defect (Arsip Lama: Atribusi Operator)',
            'qc_inspections + defect_records' => 'Hasil Inspeksi QC & Catatan Defect Aktual',
            'qc_inspections' => 'Catatan Inspeksi QC Harian',
            'qc_audit_verification' => 'Hasil Audit Verifikasi QA / SPV QC',
            'defect_records (root_cause=operator)' => 'Catatan Defect QC (Arsip Lama: Atribusi Operator)',
            'defect_records' => 'Catatan Defect Hasil Inspeksi QC',
            'rework_records + qc_inspections' => 'Catatan Rework & Hasil Inspeksi QC',
            'rework_records + production_records' => 'Catatan Perbaikan Ulang (Rework)',
            'rework_records' => 'Catatan Perbaikan Ulang (Rework)',
            'employee_skills + skill_assessments' => 'Asesmen Skill Matrix Terverifikasi (IE)',
            'skill_assessments' => 'Asesmen Skill Matrix (IE)',
            'efficiency_records' => 'Catatan Efisiensi SMV & Line Balancing',
            'smv_standards' => 'Master Standar SMV Style (IE)',
            'safety_inspections (individual)' => 'Inspeksi K3 Individu (APD & SOP)',
            'safety_inspections.checklist_results (6 items)' => 'Checklist Keselamatan Kerja (6 Item Terverifikasi)',
            'safety_inspections' => 'Catatan Inspeksi Keselamatan Kerja (K3)',
            'safety_violations (status=verified)' => 'Log Pelanggaran K3 Terverifikasi',
            'safety_violations + safety_inspections' => 'Log Pelanggaran & Inspeksi K3',
            'safety_violations' => 'Log Pelanggaran Keselamatan Kerja (K3)',
            'five_s_audits (attribution=individual)' => 'Audit 5R Area Kerja Individu',
            'five_s_audits + audit_findings' => 'Audit 5R Individu (Arsip Lama + Temuan)',
            'cutting_qc_logs' => 'Log Cek Akurasi Potong Cutting',
            'cutting_marker_records' => 'Laporan Efisiensi Marker & Kain',
            'cutting_bundling_checks' => 'Pengecekan Bundling Panel Cutting',
            'production_sop_audits' => 'Audit Kepatuhan SOP Produksi',
            'finishing_handling_audits' => 'Audit Penanganan Produk Finishing',
            'packing_audit_logs' => 'Log Audit Isi Karton & Packing List',
            'warehouse_stock_audits' => 'Hasil Cycle Count / Stock Opname Gudang',
            'warehouse_picking_logs' => 'Log Picking Roll Kain & Aksesoris',
            'warehouse_dispatch_logs' => 'Log Distribusi Material ke Lini',
            'warehouse_activity_logs' => 'Log Aktivitas Bongkar Muat Gudang',
            'warehouse_storage_audits' => 'Audit FIFO/FEFO & Label Rak Gudang',
            'maintenance_work_orders' => 'Log Work Order Perbaikan Mesin (MTTR)',
            'preventive_maintenance_logs' => 'Jadwal & Realisasi Preventive Maintenance',
            'downtime_records (category=machine_breakdown)' => 'Log Machine Breakdown / Downtime Mesin',
            'production_orders + ppic_schedules' => 'Jadwal Induk & Realisasi Produksi (PPIC)',
            'ppic_material_readiness' => 'Status Kesiapan Kain & Trim (PPIC)',
            'ppic_wip_audits' => 'Audit Stok WIP & Alokasi (PPIC)',
            'ppic_compliance_logs' => 'Log Kepatuhan Jadwal PPIC',
            'qa_audit_records' => 'Hasil Audit Teknis & Buyer (QA)',
            'qa_capa_records' => 'Catatan Penyelesaian CAPA (QA)',
            'qa_sop_checks' => 'Verifikasi SOP Mutu & Kalibrasi (QA)',
            'purchasing_po_logs' => 'Log Purchase Order & Pengiriman Supplier',
            'purchasing_cost_records' => 'Catatan Harga Pembelian vs Budget',
            'purchasing_audits' => 'Audit Akurasi & Kelengkapan Dokumen PO',
            'engineering_uptime_logs' => 'Log Uptime Listrik & Fasilitas Pabrik',
            'engineering_projects' => 'Realisasi Proyek Instalasi & Modifikasi',
            'engineering_energy_logs' => 'Log Efisiensi Konsumsi Energi Listrik',
            'engineering_inspections' => 'Uji Kelayakan Teknis Fasilitas',
            'utility_operation_logs' => 'Log Operasional Boiler & Kompresor',
            'utility_env_logs' => 'Uji Baku Mutu WWTP / IPAL & Lingkungan',
            'utility_incident_logs' => 'Log Respons Gangguan Utilitas',
            'utility_consumption_logs' => 'Log Pemakaian Air & Bahan Bakar Boiler',
            'sample_approvals' => 'Status Approval Sampel Buyer',
            'sample_orders' => 'Log Tenggat Pengiriman Sampel',
            'sample_qc_checks' => 'Pengecekan Ukuran & Pola Techpack',
            'laundry_batch_logs' => 'Log Resep Kimia, Suhu & Batch Cuci',
            'security_patrol_logs' => 'Log Patroli Pos & Buku Mutasi Shift',
            'security_sop_audits' => 'Checklist SOP Pemeriksaan Keluar-Masuk',
            'security_incident_logs' => 'Berita Acara Insiden Keamanan',
            'driver_trip_logs' => 'Log Ketepatan Waktu Pengiriman (Trip)',
            'vehicle_check_logs' => 'Checklist Pengecekan Kendaraan Harian',
            'driver_delivery_audits' => 'Audit Surat Jalan, BBM & Safety Driving',
            'admin_document_audits' => 'Audit Akurasi Laporan & Data Entry',
            'admin_service_logs' => 'Log Penyelesaian Tugas / Input Sesuai SLA',
            'admin_compliance_checks' => 'Checklist Kesiapan Arsip & Audit',
        ];

        $key = trim($raw);
        if (isset($map[$key])) {
            return $map[$key];
        }

        return ucwords(str_replace(['_', '+'], [' ', ' & '], $key));
    }

    public function selectProfile(int $profileId): void
    {
        $this->selectedProfileId = $profileId;
        $this->sourceFilter = '';
        $this->showArchivedIndicators = false;
        $this->showWeightHistoryDrawer = false;
        $this->historyIndicatorId = null;
    }

    public function updatedProfDepartmentId(): void
    {
        $this->prof_section_id = '';
        $this->prof_position_id = '';
    }

    public function updatedProfSectionId(): void
    {
        $this->prof_position_id = '';
    }

    // --- Profile Create / Edit ---
    public function openProfileModal(?int $id = null): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);
        $this->resetValidation();
        $this->editingProfileId = $id;

        if ($id) {
            $prof = AssessmentProfile::query()->findOrFail($id);
            $this->prof_code = $prof->code;
            $this->prof_name = $prof->name;
            $this->prof_department_id = (string) ($prof->department_id ?? '');
            $this->prof_section_id = (string) ($prof->section_id ?? '');
            $this->prof_position_id = (string) ($prof->position_id ?? '');
            $this->prof_job_family = $prof->job_family;
            $this->prof_effective_date = $prof->effective_date->toDateString();
            $this->prof_description = (string) ($prof->description ?? '');
            $this->prof_is_active = $prof->is_active;
            $this->prof_reason = '';
        } else {
            $this->reset(['prof_code', 'prof_name', 'prof_department_id', 'prof_section_id', 'prof_position_id', 'prof_description', 'prof_reason']);
            $this->prof_job_family = 'sewing';
            $this->prof_effective_date = now()->toDateString();
            $this->prof_is_active = true;
        }

        $this->showProfileModal = true;
    }

    public function saveProfile(KpiConfigurationService $kpiService): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);

        $rules = [
            'prof_code' => ['required', 'string', 'max:50', Rule::unique('assessment_profiles', 'code')->ignore($this->editingProfileId)],
            'prof_name' => ['required', 'string', 'max:150'],
            'prof_department_id' => ['nullable', 'exists:departments,id'],
            'prof_section_id' => ['nullable', 'exists:sections,id'],
            'prof_position_id' => ['nullable', 'exists:positions,id'],
            'prof_job_family' => ['required', 'string', 'max:40'],
            'prof_effective_date' => ['required', 'date'],
            'prof_description' => ['nullable', 'string', 'max:1000'],
        ];

        if ($this->editingProfileId) {
            $rules['prof_reason'] = ['required', 'string', 'min:5', 'max:300'];
        }

        $validated = $this->validate($rules, [
            'prof_code.required' => 'Kode profil KPI wajib diisi.',
            'prof_code.unique' => 'Kode profil KPI sudah digunakan.',
            'prof_name.required' => 'Nama profil KPI wajib diisi.',
            'prof_reason.required' => 'Alasan perubahan wajib diisi untuk audit trail.',
        ]);

        if ($this->editingProfileId) {
            $prof = AssessmentProfile::query()->findOrFail($this->editingProfileId);
            $kpiService->updateProfile($prof, [
                'code' => $validated['prof_code'],
                'name' => $validated['prof_name'],
                'department_id' => $validated['prof_department_id'] ?: null,
                'section_id' => $validated['prof_section_id'] ?: null,
                'position_id' => $validated['prof_position_id'] ?: null,
                'job_family' => $validated['prof_job_family'],
                'description' => $validated['prof_description'] ?: null,
                'is_active' => $this->prof_is_active,
            ], $validated['prof_reason']);

            $this->dispatch('toast', type: 'success', message: "Profil KPI {$prof->name} berhasil diperbarui.");
        } else {
            $created = $kpiService->createProfile([
                'code' => $validated['prof_code'],
                'name' => $validated['prof_name'],
                'department_id' => $validated['prof_department_id'] ?: null,
                'section_id' => $validated['prof_section_id'] ?: null,
                'position_id' => $validated['prof_position_id'] ?: null,
                'job_family' => $validated['prof_job_family'],
                'effective_date' => $validated['prof_effective_date'],
                'description' => $validated['prof_description'] ?: null,
                'is_active' => $this->prof_is_active,
            ]);

            $this->selectedProfileId = $created->id;
            $this->dispatch('toast', type: 'success', message: "Profil KPI {$created->name} berhasil dibuat dengan bobot default 100%.");
        }

        $this->showProfileModal = false;
    }

    // --- Source Weight Configuration (Versioned) ---
    public function openWeightModal(): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);
        $profile = AssessmentProfile::query()->with('activeWeights')->findOrFail($this->selectedProfileId);

        $this->resetValidation();
        $this->weightInputs = [];
        foreach (AssessmentSource::cases() as $source) {
            $existing = $profile->activeWeights->firstWhere('source_module', $source);
            $this->weightInputs[$source->value] = [
                'weight_pct' => $existing ? (string) $existing->weight_pct : $source->defaultWeight(),
                'is_required' => $existing ? $existing->is_required : true,
            ];
        }

        $this->weight_effective_date = now()->toDateString();
        $this->weight_change_notes = '';
        $this->showWeightModal = true;
    }

    public function saveWeights(KpiConfigurationService $kpiService): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);
        $profile = AssessmentProfile::query()->findOrFail($this->selectedProfileId);

        $this->validate([
            'weight_effective_date' => ['required', 'date'],
            'weight_change_notes' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'weight_effective_date.required' => 'Tanggal efektif bobot baru wajib diisi.',
            'weight_change_notes.required' => 'Catatan alasan perubahan bobot wajib diisi.',
        ]);

        $newVersion = $kpiService->updateSourceWeights(
            $profile,
            $this->weightInputs,
            $this->weight_effective_date,
            $this->weight_change_notes
        );

        $this->showWeightModal = false;
        $this->dispatch('toast', type: 'success', message: "Bobot penilaian versi v{$newVersion} berhasil diterbitkan (total 100.00%).");
    }

    public function weightInputsTotal(): string
    {
        $sum = '0.00';
        foreach (AssessmentSource::cases() as $source) {
            $val = $this->weightInputs[$source->value]['weight_pct'] ?? '0';
            if (is_numeric($val)) {
                $sum = bcadd($sum, number_format((float) $val, 2, '.', ''), 2);
            }
        }

        return $sum;
    }

    // --- Indicator Create / Edit ---
    public function openIndicatorModal(?int $id = null): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);
        $this->resetValidation();
        $this->editingIndicatorId = $id;

        if ($id) {
            $ind = AssessmentIndicator::query()->findOrFail($id);
            $this->ind_source_module = $ind->source_module->value;
            $this->ind_code = $ind->code;
            $this->ind_name = $ind->name;
            $this->ind_description = (string) ($ind->description ?? '');
            $this->ind_data_source = $ind->data_source;
            $this->ind_weight_pct = (string) $ind->weight_pct;
            $this->ind_min_score = (string) $ind->min_score;
            $this->ind_max_score = (string) $ind->max_score;
            $this->ind_applicable_position_id = (string) ($ind->applicable_position_id ?? '');
            $this->ind_effective_date = $ind->effective_date->toDateString();
            $this->ind_is_active = $ind->is_active;
            $this->ind_update_reason = '';
        } else {
            $this->reset([
                'ind_code', 'ind_name', 'ind_description', 'ind_data_source',
                'ind_applicable_position_id', 'ind_update_reason', 'ind_formula_expression',
            ]);
            $this->ind_source_module = $this->sourceFilter !== '' ? $this->sourceFilter : AssessmentSource::PRODUCTION->value;
            $this->ind_weight_pct = '20.00';
            $this->ind_min_score = '0.00';
            $this->ind_max_score = '100.00';
            $this->ind_effective_date = now()->toDateString();
            $this->ind_is_active = true;
            $this->ind_formula_type = FormulaType::PERCENTAGE->value;
            $this->ind_formula_expression = '(realisasi / target) * 100';
            $this->ind_parameters_json = '{"cap_max": 100}';
            $this->showAdvancedIndicatorFormula = false;
        }

        $this->showIndicatorModal = true;
    }

    public function updatedIndFormulaType(string $value): void
    {
        if ($this->editingIndicatorId) {
            return;
        }

        $defaults = $this->defaultFormulaTemplateForType($value);
        $this->ind_formula_expression = $defaults['expression'];
        $this->ind_parameters_json = json_encode($defaults['params'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    public function saveIndicator(KpiConfigurationService $kpiService): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);
        $profile = AssessmentProfile::query()->findOrFail($this->selectedProfileId);

        if ($this->editingIndicatorId) {
            $indicator = AssessmentIndicator::query()
                ->where('assessment_profile_id', $profile->id)
                ->findOrFail($this->editingIndicatorId);

            $validated = $this->validate([
                'ind_name' => ['required', 'string', 'max:150'],
                'ind_description' => ['nullable', 'string', 'max:1000'],
                'ind_data_source' => ['required', 'string', 'max:150'],
                'ind_weight_pct' => ['required', 'numeric', 'gt:0', 'lte:100'],
                'ind_min_score' => ['required', 'numeric', 'min:0'],
                'ind_max_score' => ['required', 'numeric', 'gt:ind_min_score'],
                'ind_applicable_position_id' => ['nullable', 'exists:positions,id'],
                'ind_update_reason' => ['required', 'string', 'min:5', 'max:300'],
            ], [
                'ind_update_reason.required' => 'Alasan pembaruan indikator wajib diisi untuk audit trail.',
            ]);

            $kpiService->updateIndicatorMetadata($indicator, [
                'name' => $validated['ind_name'],
                'description' => $validated['ind_description'] ?: null,
                'data_source' => $validated['ind_data_source'],
                'weight_pct' => $validated['ind_weight_pct'],
                'min_score' => $validated['ind_min_score'],
                'max_score' => $validated['ind_max_score'],
                'applicable_position_id' => $validated['ind_applicable_position_id'] ?: null,
                'is_active' => $this->ind_is_active,
            ], $validated['ind_update_reason']);

            $this->showIndicatorModal = false;
            $this->dispatch('toast', type: 'success', message: "Metadata indikator {$indicator->name} berhasil diperbarui.");

            return;
        }

        $validated = $this->validate([
            'ind_source_module' => ['required', Rule::enum(AssessmentSource::class)],
            'ind_code' => [
                'required', 'string', 'max:60',
                Rule::unique('assessment_indicators', 'code')->where('assessment_profile_id', $profile->id),
            ],
            'ind_name' => ['required', 'string', 'max:150'],
            'ind_description' => ['nullable', 'string', 'max:1000'],
            'ind_data_source' => ['required', 'string', 'max:150'],
            'ind_weight_pct' => ['required', 'numeric', 'gt:0', 'lte:100'],
            'ind_min_score' => ['required', 'numeric', 'min:0'],
            'ind_max_score' => ['required', 'numeric', 'gt:ind_min_score'],
            'ind_applicable_position_id' => ['nullable', 'exists:positions,id'],
            'ind_effective_date' => ['required', 'date'],
            'ind_formula_type' => ['required', Rule::enum(FormulaType::class)],
            'ind_formula_expression' => ['required', 'string', 'min:3', 'max:500'],
            'ind_parameters_json' => ['nullable', 'json'],
        ], [
            'ind_code.unique' => 'Kode indikator sudah digunakan pada profil ini.',
            'ind_formula_expression.required' => 'Ekspresi formula standar wajib diisi.',
            'ind_parameters_json.json' => 'Parameter tambahan harus berupa format JSON yang valid.',
        ]);

        $params = $validated['ind_parameters_json'] ? json_decode($validated['ind_parameters_json'], true) : [];

        $created = $kpiService->createIndicator($profile, [
            'source_module' => $validated['ind_source_module'],
            'code' => $validated['ind_code'],
            'name' => $validated['ind_name'],
            'description' => $validated['ind_description'] ?: null,
            'data_source' => $validated['ind_data_source'],
            'weight_pct' => $validated['ind_weight_pct'],
            'min_score' => $validated['ind_min_score'],
            'max_score' => $validated['ind_max_score'],
            'applicable_position_id' => $validated['ind_applicable_position_id'] ?: null,
            'effective_date' => $validated['ind_effective_date'],
            'is_active' => $this->ind_is_active,
        ], [
            'formula_type' => $validated['ind_formula_type'],
            'formula_expression' => $validated['ind_formula_expression'],
            'parameters_json' => is_array($params) ? $params : [],
            'effective_date' => $validated['ind_effective_date'],
            'change_notes' => 'Inisialisasi formula awal versi 1.',
        ]);

        $this->showIndicatorModal = false;
        $this->dispatch('toast', type: 'success', message: "Indikator {$created->name} beserta formula v1 berhasil ditambahkan.");
    }

    // --- Publish New Formula Version (Immutable Versioning) ---
    public function openFormulaModal(int $indicatorId): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);
        $indicator = AssessmentIndicator::query()->with('currentFormula')->findOrFail($indicatorId);

        $this->resetValidation();
        $this->formulaIndicatorId = $indicator->id;
        $this->formulaIndicatorCode = strtoupper($indicator->code);
        $this->formulaIndicatorLabel = "{$indicator->name} ({$indicator->code} · Versi {$indicator->version})";
        $this->formulaIndicatorDescription = (string) ($indicator->description ?? '');
        $this->new_formula_type = $indicator->currentFormula?->formula_type->value ?? FormulaType::PERCENTAGE->value;
        $this->new_formula_expression = $indicator->currentFormula?->formula_expression ?? '';

        $params = is_array($indicator->currentFormula?->parameters_json)
            ? $indicator->currentFormula->parameters_json
            : [];

        $this->hydrateVisualRuleFields($params);

        $this->new_parameters_json = $params !== []
            ? json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
            : '{}';
        $this->new_formula_effective_date = now()->toDateString();
        $this->new_formula_change_notes = '';
        $this->showAdvancedFormula = false;
        $this->showFormulaModal = true;
    }

    public function updatedNewFormulaType(): void
    {
        $defaults = $this->defaultFormulaTemplateForType($this->new_formula_type);
        if (trim($this->new_formula_expression) === '') {
            $this->new_formula_expression = $defaults['expression'];
        }
        $this->syncVisualRuleToJson();
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'rule_')) {
            $this->syncVisualRuleToJson();
        }

        if (preg_match('/^weightInputs\.([a-z_]+)\.weight_pct$/', $property, $matches) === 1) {
            $sourceKey = $matches[1];
            $val = $this->weightInputs[$sourceKey]['weight_pct'] ?? '0';
            if (is_numeric($val) && (float) $val <= 0.0) {
                $this->weightInputs[$sourceKey]['is_required'] = false;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function hydrateVisualRuleFields(array $params): void
    {
        $this->rule_cap_max = (string) ($params['cap_max'] ?? '100');
        $this->rule_target_min = isset($params['target_min']) ? (string) $params['target_min'] : '';
        $this->rule_penalty_multiplier = (string) ($params['penalty_multiplier'] ?? '12');
        $this->rule_grace_minutes = (string) ($params['grace_minutes'] ?? '5');
        $this->rule_sp1_penalty = (string) ($params['sp1_penalty'] ?? '15');
        $this->rule_sp2_penalty = (string) ($params['sp2_penalty'] ?? '30');
        $this->rule_sp3_penalty = (string) ($params['sp3_penalty'] ?? '50');
        $this->rule_minor_penalty = (string) ($params['minor'] ?? '10');
        $this->rule_major_penalty = (string) ($params['major'] ?? '25');
        $this->rule_critical_penalty = (string) ($params['critical'] ?? '50');
        $this->rule_sla_minutes = (string) ($params['sla_minutes'] ?? '30');
        $this->rule_penalty_per_case = (string) ($params['penalty_per_violation'] ?? $params['penalty_per_incident'] ?? '10');
        $this->rule_consistency_threshold = (string) ($params['consistency_threshold_pct'] ?? '95');
    }

    private function syncVisualRuleToJson(): void
    {
        $params = [];
        $code = $this->formulaIndicatorCode;

        if ($this->new_formula_type === FormulaType::DEFECT_RATE->value) {
            $mult = max(1, (int) $this->rule_penalty_multiplier);
            $params = [
                'penalty_multiplier' => $mult,
            ];
            if (preg_match('/\*\s*\d+\)\)$/', $this->new_formula_expression)) {
                $this->new_formula_expression = (string) preg_replace('/\*\s*\d+\)\)$/', "* {$mult}))", $this->new_formula_expression);
            }
        } elseif ($this->new_formula_type === FormulaType::PRODUCTIVITY->value) {
            $params = [
                'cap_max' => max(1, (int) $this->rule_cap_max),
            ];
        } elseif ($this->new_formula_type === FormulaType::TARGET_ACHIEVEMENT->value) {
            $params = ['cap_max' => max(1, (int) $this->rule_cap_max)];
        } elseif ($this->new_formula_type === FormulaType::SKILL_BASED->value) {
            $params = ['scale' => [0, 25, 50, 75, 100]];
        } elseif ($this->new_formula_type === FormulaType::THRESHOLD->value) {
            if ($code === 'HRD-DSP') {
                $params = [
                    'sp1_penalty' => max(0, (int) $this->rule_sp1_penalty),
                    'sp2_penalty' => max(0, (int) $this->rule_sp2_penalty),
                    'sp3_penalty' => max(0, (int) $this->rule_sp3_penalty),
                ];
            } elseif ($code === 'HSE-VIO') {
                $params = [
                    'minor' => max(0, (int) $this->rule_minor_penalty),
                    'major' => max(0, (int) $this->rule_major_penalty),
                    'critical' => max(0, (int) $this->rule_critical_penalty),
                ];
            } elseif (str_contains($code, 'MTTR') || str_contains($code, 'RSP')) {
                $sla = max(1, (int) $this->rule_sla_minutes);
                $params = ['sla_minutes' => $sla];
            } else {
                $pen = max(0, (int) $this->rule_penalty_per_case);
                $params = ['penalty_per_incident' => $pen];
            }
        } else {
            // Percentage & other standard types
            if ($code === 'HRD-PNC') {
                $params['grace_minutes'] = max(0, (int) $this->rule_grace_minutes);
            } elseif ($code === 'HRD-REG') {
                $params['penalty_per_violation'] = max(0, (int) $this->rule_penalty_per_case);
            } elseif ($code === 'PROD-CST') {
                $params['consistency_threshold_pct'] = max(1, min(100, (int) $this->rule_consistency_threshold));
            } else {
                $params['cap_max'] = max(1, (int) $this->rule_cap_max);
                if ($this->rule_target_min !== '' && is_numeric($this->rule_target_min)) {
                    $params['target_min'] = (float) $this->rule_target_min;
                }
            }
        }

        $this->new_parameters_json = json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    /**
     * @return array{expression: string, params: array<string, mixed>}
     */
    private function defaultFormulaTemplateForType(string $type): array
    {
        return match ($type) {
            FormulaType::TARGET_ACHIEVEMENT->value => [
                'expression' => 'min(cap_max, (earned_standard_minutes / target_standard_minutes) * 100)',
                'params' => ['cap_max' => 100],
            ],
            FormulaType::DEFECT_RATE->value => [
                'expression' => 'max(0, 100 - ((actual_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))',
                'params' => ['penalty_multiplier' => 12],
            ],
            FormulaType::PRODUCTIVITY->value => [
                'expression' => 'min(cap_max, (earned_standard_minutes / actual_working_minutes) * 100)',
                'params' => ['cap_max' => 100],
            ],
            FormulaType::SKILL_BASED->value => [
                'expression' => 'avg(verified_skill_scores_L0_to_L4)',
                'params' => ['scale' => [0, 25, 50, 75, 100]],
            ],
            FormulaType::THRESHOLD->value => [
                'expression' => 'max(0, 100 - (verified_incidents * 15))',
                'params' => ['penalty_per_incident' => 15],
            ],
            default => [
                'expression' => '(realisasi / target) * 100',
                'params' => ['cap_max' => 100],
            ],
        };
    }

    /**
     * Plain-Indonesian live calculation preview lines shown in the visual rule builder modal.
     *
     * @return list<string>
     */
    public function formulaPreviewExamples(): array
    {
        $code = $this->formulaIndicatorCode;
        $cap = max(1, (int) $this->rule_cap_max);

        if ($this->new_formula_type === FormulaType::DEFECT_RATE->value) {
            $mult = max(1, (int) $this->rule_penalty_multiplier);
            $s1 = max(0, 100 - (1 * $mult));
            $s2 = max(0, 100 - (2 * $mult));
            $s5 = max(0, 100 - (5 * $mult));

            return [
                'Cacat / rework aktual 0% → Skor sempurna 100',
                "Cacat / rework aktual 1% → 100 − (1 × {$mult}) = Skor {$s1}",
                "Cacat / rework aktual 2% → 100 − (2 × {$mult}) = Skor {$s2}",
                "Cacat / rework aktual 5% → 100 − (5 × {$mult}) = Skor {$s5}",
                'Berbasis data aktual hasil inspeksi / produksi (tanpa atribusi dugaan penyebab)',
            ];
        }

        if ($this->new_formula_type === FormulaType::THRESHOLD->value) {
            if ($code === 'HRD-DSP') {
                $p1 = max(0, (int) $this->rule_sp1_penalty);
                $p2 = max(0, (int) $this->rule_sp2_penalty);
                $p3 = max(0, (int) $this->rule_sp3_penalty);

                return [
                    'Tanpa SP aktif → Skor 100',
                    'SP1 aktif → Skor '.max(0, 100 - $p1)." (potongan -{$p1})",
                    'SP2 aktif → Skor '.max(0, 100 - $p2)." (potongan -{$p2})",
                    'SP3 aktif → Skor '.max(0, 100 - $p3)." (potongan -{$p3})",
                ];
            }
            if ($code === 'HSE-VIO') {
                $m = max(0, (int) $this->rule_minor_penalty);
                $mj = max(0, (int) $this->rule_major_penalty);
                $cr = max(0, (int) $this->rule_critical_penalty);

                return [
                    'Tanpa pelanggaran K3 terverifikasi → Skor 100',
                    '1 Pelanggaran Ringan → Skor '.max(0, 100 - $m)." (-{$m})",
                    '1 Pelanggaran Sedang → Skor '.max(0, 100 - $mj)." (-{$mj})",
                    '1 Pelanggaran Kritis → Skor '.max(0, 100 - $cr)." (-{$cr})",
                ];
            }
            if (str_contains($code, 'MTTR') || str_contains($code, 'RSP')) {
                $sla = max(1, (int) $this->rule_sla_minutes);

                return [
                    "Rata-rata penanganan ≤ {$sla} menit → Skor 100 (sesuai SLA)",
                    'Melebihi target '.($sla * 2).' menit → Skor turun bertahap',
                ];
            }
            $pen = max(0, (int) $this->rule_penalty_per_case);

            return [
                '0 kasus/insiden → Skor 100',
                '1 kasus terverifikasi → Skor '.max(0, 100 - $pen)." (potongan -{$pen})",
                '2 kasus terverifikasi → Skor '.max(0, 100 - ($pen * 2)).' (potongan -'.($pen * 2).')',
            ];
        }

        if ($this->new_formula_type === FormulaType::SKILL_BASED->value) {
            return [
                'L0 (Belum bisa) = 0 · L1 (Dasar) = 25 · L2 (Dibimbing) = 50',
                'L3 (Mandiri & Sesuai Target) = 75 · L4 (Ahli / Bisa Melatih) = 100',
            ];
        }

        if ($this->new_formula_type === FormulaType::PRODUCTIVITY->value) {
            if (! SystemSetting::isSmvEnabled()) {
                return [
                    "Produktivitas manpower line 95% (output per orang-jam aktual vs standar target line) → Skor 95 (maks. {$cap})",
                    'Ditarik hanya pada hari hadir operator di line (tanpa SMV dan tanpa pengurangan downtime manual)',
                ];
            }

            return [
                "Produktivitas kerja aktual 95% (Earned SMV ÷ Jam Kerja Aktual) → Skor 95 (maks. {$cap})",
                'Berbasis data produksi & jam kerja aktual tercatat (tanpa pengurangan downtime manual)',
            ];
        }

        if ($code === 'PROD-CST') {
            $thr = max(1, min(100, (int) $this->rule_consistency_threshold));

            return [
                "Target harian Line tercapai ≥ {$thr}% pada 20 dari 20 hari hadir → Skor 100",
                "Target harian Line tercapai ≥ {$thr}% pada 18 dari 20 hari hadir → Skor 90.00",
                'Hanya menghitung hari kerja di mana operator tercatat hadir (absensi HRD)',
            ];
        }

        if ($code === 'HRD-PNC') {
            $g = max(0, (int) $this->rule_grace_minutes);

            return [
                "Scan masuk terlambat ≤ {$g} menit dari jadwal → masih dianggap tepat waktu",
                '19 dari 20 hari tepat waktu → Skor 95.00',
            ];
        }

        if ($code === 'HRD-REG') {
            $p = max(0, (int) $this->rule_penalty_per_case);

            return [
                'Patuh penuh Peraturan Perusahaan → Skor 100',
                '1 pelanggaran terverifikasi → Skor '.max(0, 100 - $p)." (potongan -{$p})",
            ];
        }

        if ($code === 'HRD-ADM') {
            return [
                "4 dari 4 berkas inti lengkap (KTP, KK, Ijazah, Kontrak/SK) → Skor {$cap}",
                '3 dari 4 berkas lengkap → Skor 75.00',
                '2 dari 4 berkas lengkap → Skor 50.00',
            ];
        }

        if ($code === 'HSE-CHK') {
            return [
                '6 dari 6 item checklist K3 terpenuhi → Skor 100',
                '5 dari 6 item terpenuhi → Skor 83.33 · 4 dari 6 item → Skor 66.67',
            ];
        }

        if (str_starts_with($code, '5R-')) {
            return [
                '4 dari 4 item checklist pilar 5R terpenuhi → Skor 100',
                '3 dari 4 item terpenuhi → Skor 75.00 · 2 dari 4 item → Skor 50.00',
                'Temuan audit 5R disimpan sebagai catatan tindak lanjut (tidak memotong skor individu)',
            ];
        }

        $lines = [
            "Realisasi 100% sesuai target → Skor 100 (batas maksimal {$cap})",
            'Realisasi 90% dari target → Skor 90.00',
            'Realisasi 75% dari target → Skor 75.00',
        ];
        if ($this->rule_target_min !== '' && is_numeric($this->rule_target_min)) {
            $lines[] = "Standar minimal yang diharapkan: ≥ {$this->rule_target_min}%";
        }

        return $lines;
    }

    /**
     * Live preview of the active indicator weight sum inside the selected module while editing/creating an indicator.
     *
     * @return array{other_sum: string, projected_sum: string, is_exact_100: bool}
     */
    public function indicatorModuleWeightPreview(): array
    {
        if (! $this->selectedProfileId || $this->ind_source_module === '') {
            return ['other_sum' => '0.00', 'projected_sum' => '0.00', 'is_exact_100' => false];
        }

        $otherSum = '0.00';
        $others = AssessmentIndicator::query()
            ->where('assessment_profile_id', $this->selectedProfileId)
            ->where('source_module', $this->ind_source_module)
            ->where('is_active', true)
            ->when($this->editingIndicatorId, fn ($q) => $q->where('id', '!=', $this->editingIndicatorId))
            ->get(['weight_pct']);

        foreach ($others as $row) {
            $otherSum = bcadd($otherSum, number_format((float) $row->weight_pct, 2, '.', ''), 2);
        }

        $currentWeight = ($this->ind_is_active && is_numeric($this->ind_weight_pct) && (float) $this->ind_weight_pct > 0)
            ? number_format((float) $this->ind_weight_pct, 2, '.', '')
            : '0.00';

        $projected = bcadd($otherSum, $currentWeight, 2);

        return [
            'other_sum' => $otherSum,
            'projected_sum' => $projected,
            'is_exact_100' => bccomp($projected, '100.00', 2) === 0,
        ];
    }

    /**
     * Order indicators in canonical module sequence (HRD -> Production -> QC -> IE -> HSE -> 5R),
     * keeping 5R pillars in Ringkas -> Rapi -> Resik -> Rawat -> Rajin order and other modules by weight descending.
     *
     * @param  Collection<int, AssessmentIndicator>  $items
     * @return Collection<int, AssessmentIndicator>
     */
    private static function sortIndicatorsCanonically(Collection $items): Collection
    {
        $moduleOrder = [
            AssessmentSource::HRD->value => 1,
            AssessmentSource::PRODUCTION->value => 2,
            AssessmentSource::QC->value => 3,
            AssessmentSource::IE->value => 4,
            AssessmentSource::HSE->value => 5,
            AssessmentSource::FIVE_S->value => 6,
        ];

        $fiveROrder = [
            '5R-RINGKAS' => 1,
            '5R-RAPI' => 2,
            '5R-RESIK' => 3,
            '5R-RAWAT' => 4,
            '5R-RAJIN' => 5,
            '5S-SEIRI' => 6,
            '5S-SEITON' => 7,
            '5S-SEISO' => 8,
            '5S-SEIKETSU' => 9,
            '5S-SHITSUKE' => 10,
        ];

        return $items->sort(static function (AssessmentIndicator $a, AssessmentIndicator $b) use ($moduleOrder, $fiveROrder): int {
            $modA = $moduleOrder[$a->source_module->value] ?? 99;
            $modB = $moduleOrder[$b->source_module->value] ?? 99;
            if ($modA !== $modB) {
                return $modA <=> $modB;
            }

            if ($a->source_module === AssessmentSource::FIVE_S) {
                $posA = $fiveROrder[strtoupper($a->code)] ?? 99;
                $posB = $fiveROrder[strtoupper($b->code)] ?? 99;
                if ($posA !== $posB) {
                    return $posA <=> $posB;
                }
            }

            $wCmp = (float) $b->weight_pct <=> (float) $a->weight_pct;
            if ($wCmp !== 0) {
                return $wCmp;
            }

            return strcmp($a->code, $b->code);
        })->values();
    }

    public function publishNewFormula(KpiConfigurationService $kpiService): void
    {
        abort_unless(Auth::user()?->can('kpi.manage'), 403);
        $indicator = AssessmentIndicator::query()->findOrFail($this->formulaIndicatorId);

        $validated = $this->validate([
            'new_formula_type' => ['required', Rule::enum(FormulaType::class)],
            'new_formula_expression' => ['required', 'string', 'min:3', 'max:500'],
            'new_parameters_json' => ['nullable', 'json'],
            'new_formula_effective_date' => ['required', 'date'],
            'new_formula_change_notes' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'new_formula_expression.required' => 'Ekspresi formula baru wajib diisi.',
            'new_parameters_json.json' => 'Parameter harus berupa JSON yang valid.',
            'new_formula_change_notes.required' => 'Catatan perubahan formula wajib diisi untuk version history.',
        ]);

        $params = $validated['new_parameters_json'] ? json_decode($validated['new_parameters_json'], true) : [];

        $formula = $kpiService->publishFormulaVersion($indicator, [
            'formula_type' => $validated['new_formula_type'],
            'formula_expression' => $validated['new_formula_expression'],
            'parameters_json' => is_array($params) ? $params : [],
            'effective_date' => $validated['new_formula_effective_date'],
            'change_notes' => $validated['new_formula_change_notes'],
        ]);

        $this->showFormulaModal = false;
        $this->dispatch('toast', type: 'success', message: "Formula versi v{$formula->version} berhasil diterbitkan tanpa mengubah histori versi sebelumnya.");
    }

    public function openFormulaHistory(int $indicatorId): void
    {
        $this->historyIndicatorId = $indicatorId;
    }

    public function closeFormulaHistory(): void
    {
        $this->historyIndicatorId = null;
    }

    public function render(): View
    {
        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];

        // Compute active employee count per department in 1 fast grouped SQL query
        $deptActiveCounts = Employee::query()
            ->select('department_id', DB::raw('COUNT(*) as cnt'))
            ->whereIn('employment_status', $activeStatuses)
            ->groupBy('department_id')
            ->pluck('cnt', 'department_id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $deptCodesById = Department::query()->pluck('code', 'id')->all();

        $sewingActiveTotal = 0;
        $washingActiveTotal = 0;
        foreach ($deptActiveCounts as $dId => $cnt) {
            $dCode = (string) ($deptCodesById[$dId] ?? '');
            if (str_starts_with($dCode, 'SEW-')) {
                $sewingActiveTotal += $cnt;
            } elseif (in_array($dCode, ['WSH', 'AWSH'], true)) {
                $washingActiveTotal += $cnt;
            }
        }

        $allProfiles = AssessmentProfile::query()
            ->with(['department', 'section', 'position'])
            ->withCount(['activeIndicators as indicators_count'])
            ->when($this->profileSearch !== '', function ($q): void {
                $term = '%'.trim($this->profileSearch).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->where('name', 'ilike', $term)
                        ->orWhere('code', 'ilike', $term)
                        ->orWhere('job_family', 'ilike', $term)
                        ->orWhereHas('department', fn ($dq) => $dq->where('name', 'ilike', $term));
                });
            })
            ->get()
            ->map(static function (AssessmentProfile $p) use ($deptActiveCounts, $sewingActiveTotal, $washingActiveTotal): AssessmentProfile {
                $empCount = match ($p->code) {
                    'KPI-SEWING' => $sewingActiveTotal > 0 ? $sewingActiveTotal : ($deptActiveCounts[$p->department_id] ?? 0),
                    'KPI-WASHING', 'KPI-LAUNDRY' => $washingActiveTotal > 0 ? $washingActiveTotal : ($deptActiveCounts[$p->department_id] ?? 0),
                    default => $p->department_id ? ($deptActiveCounts[$p->department_id] ?? 0) : 0,
                };
                $p->setAttribute('covered_employees_count', $empCount);
                $p->setAttribute('display_name', preg_replace('/^Template KPI\s*[—–-]\s*/u', '', $p->name));

                return $p;
            })
            ->sortBy([
                ['covered_employees_count', 'desc'],
                ['display_name', 'asc'],
            ])
            ->values();

        $activeProfiles = $allProfiles->filter(static fn (AssessmentProfile $p): bool => (int) $p->getAttribute('covered_employees_count') > 0)->values();
        $extraProfiles = $allProfiles->filter(static fn (AssessmentProfile $p): bool => (int) $p->getAttribute('covered_employees_count') === 0)->values();

        // If DB has active employees mapped, show active department profiles first (plus extra templates when toggled or searching)
        $visibleProfiles = ($activeProfiles->isNotEmpty() && ! $this->showExtraTemplates && $this->profileSearch === '')
            ? $activeProfiles
            : $allProfiles;

        $selectedProfile = $this->selectedProfileId
            ? AssessmentProfile::query()
                ->with([
                    'department',
                    'section',
                    'position',
                    'activeWeights',
                    'weights.createdByUser',
                ])
                ->find($this->selectedProfileId)
            : $visibleProfiles->first();

        if ($selectedProfile) {
            $selCount = match ($selectedProfile->code) {
                'KPI-SEWING' => $sewingActiveTotal > 0 ? $sewingActiveTotal : ($deptActiveCounts[$selectedProfile->department_id] ?? 0),
                'KPI-WASHING', 'KPI-LAUNDRY' => $washingActiveTotal > 0 ? $washingActiveTotal : ($deptActiveCounts[$selectedProfile->department_id] ?? 0),
                default => $selectedProfile->department_id ? ($deptActiveCounts[$selectedProfile->department_id] ?? 0) : 0,
            };
            $selectedProfile->setAttribute('covered_employees_count', $selCount);
            $selectedProfile->setAttribute('display_name', preg_replace('/^Template KPI\s*[—–-]\s*/u', '', $selectedProfile->name));
        }

        $allProfileIndicators = $selectedProfile
            ? AssessmentIndicator::query()
                ->with(['currentFormula', 'applicablePosition'])
                ->withCount('formulas')
                ->where('assessment_profile_id', $selectedProfile->id)
                ->get()
            : collect();

        $activeProfileIndicators = self::sortIndicatorsCanonically(
            $allProfileIndicators->filter(static fn (AssessmentIndicator $i): bool => $i->is_active)
        );
        $archivedProfileIndicators = self::sortIndicatorsCanonically(
            $allProfileIndicators->filter(static fn (AssessmentIndicator $i): bool => ! $i->is_active)
        );

        $indicatorCountsBySource = [];
        $indicatorWeightSumsBySource = [];
        $unbalancedModules = [];
        foreach (AssessmentSource::cases() as $src) {
            $modItems = $activeProfileIndicators
                ->filter(static fn (AssessmentIndicator $i): bool => $i->source_module === $src);
            $indicatorCountsBySource[$src->value] = $modItems->count();

            $sum = '0.00';
            foreach ($modItems as $item) {
                $sum = bcadd($sum, number_format((float) $item->weight_pct, 2, '.', ''), 2);
            }
            $indicatorWeightSumsBySource[$src->value] = $sum;

            if ($modItems->isNotEmpty() && bccomp($sum, '100.00', 2) !== 0) {
                $unbalancedModules[$src->value] = [
                    'label' => $src->shortLabel(),
                    'sum' => $sum,
                ];
            }
        }

        $activeSourceFilter = $this->sourceFilter;
        $indicators = $activeSourceFilter !== ''
            ? $activeProfileIndicators->filter(static fn (AssessmentIndicator $i): bool => $i->source_module->value === $activeSourceFilter)->values()
            : $activeProfileIndicators;

        $groupedIndicators = [];
        foreach (AssessmentSource::cases() as $src) {
            if ($activeSourceFilter !== '' && $activeSourceFilter !== $src->value) {
                continue;
            }
            $modItems = $indicators->filter(static fn (AssessmentIndicator $i): bool => $i->source_module === $src)->values();
            if ($modItems->isNotEmpty()) {
                $groupedIndicators[] = [
                    'source' => $src,
                    'items' => $modItems,
                    'weight_sum' => $indicatorWeightSumsBySource[$src->value] ?? '0.00',
                    'is_balanced' => bccomp($indicatorWeightSumsBySource[$src->value] ?? '0.00', '100.00', 2) === 0,
                ];
            }
        }

        $archivedIndicators = $activeSourceFilter !== ''
            ? $archivedProfileIndicators->filter(static fn (AssessmentIndicator $i): bool => $i->source_module->value === $activeSourceFilter)->values()
            : $archivedProfileIndicators;

        $historyIndicator = $this->historyIndicatorId
            ? AssessmentIndicator::query()->with(['formulas.createdByUser'])->find($this->historyIndicatorId)
            : null;

        $weightHistoryByVersion = $selectedProfile
            ? $selectedProfile->weights->groupBy('version')
            : collect();

        $departments = Department::query()->where('is_active', true)->orderBy('name')->get();
        $profSections = $this->prof_department_id !== ''
            ? Section::query()->where('department_id', (int) $this->prof_department_id)->orderBy('name')->get()
            : collect();
        $profPositions = $this->prof_department_id !== ''
            ? Position::query()
                ->where('department_id', (int) $this->prof_department_id)
                ->when($this->prof_section_id !== '', fn ($q) => $q->where('section_id', (int) $this->prof_section_id))
                ->orderBy('name')
                ->get()
            : collect();

        $profilePositions = $selectedProfile && $selectedProfile->department_id
            ? Position::query()->where('department_id', $selectedProfile->department_id)->where('is_active', true)->orderBy('name')->get()
            : Position::query()->where('is_active', true)->orderBy('name')->get();

        return view('livewire.kpi.kpi-manager', [
            'profiles' => $visibleProfiles,
            'activeProfilesCount' => $activeProfiles->count(),
            'extraProfilesCount' => $extraProfiles->count(),
            'selectedProfile' => $selectedProfile,
            'indicators' => $indicators,
            'groupedIndicators' => $groupedIndicators,
            'allIndicatorsCount' => $activeProfileIndicators->count(),
            'archivedIndicators' => $archivedIndicators,
            'archivedIndicatorsCount' => $archivedProfileIndicators->count(),
            'indicatorCountsBySource' => $indicatorCountsBySource,
            'indicatorWeightSumsBySource' => $indicatorWeightSumsBySource,
            'unbalancedModules' => $unbalancedModules,
            'historyIndicator' => $historyIndicator,
            'weightHistoryByVersion' => $weightHistoryByVersion,
            'sources' => AssessmentSource::cases(),
            'formulaTypes' => FormulaType::cases(),
            'departments' => $departments,
            'profSections' => $profSections,
            'profPositions' => $profPositions,
            'profilePositions' => $profilePositions,
            'liveWeightSum' => $this->showWeightModal ? $this->weightInputsTotal() : '100.00',
            'indicatorModulePreview' => $this->showIndicatorModal ? $this->indicatorModuleWeightPreview() : null,
            'formulaPreviewLines' => $this->showFormulaModal ? $this->formulaPreviewExamples() : [],
        ])->layout('layouts.app', [
            'title' => 'Konfigurasi KPI & Penilaian',
            'breadcrumbs' => [
                ['label' => 'Organisasi & KPI'],
                ['label' => 'Konfigurasi KPI'],
            ],
        ]);
    }
}
