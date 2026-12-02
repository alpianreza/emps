<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Employee\Enums\DocumentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeDocument;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Enums\LeaveType;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Services\HrdService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class HrdDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (AttendanceSchedule::query()->exists()) {
            return;
        }

        /** @var HrdService $hrdService */
        $hrdService = app(HrdService::class);

        $hrdAdmin = User::query()->where('email', 'hrd.admin@ptyhs.com')->first();
        $hrdManager = User::query()->where('email', 'hrd.manager@ptyhs.com')->first();
        $actorId = $hrdAdmin?->id ?? $hrdManager?->id;

        $employees = Employee::query()->orderBy('id')->get();
        if ($employees->isEmpty()) {
            return;
        }

        // Seed 2 months: October 2026 and November 2026
        $months = [
            [2026, 10],
            [2026, 11],
        ];

        $now = now();
        $scheduleRows = [];
        $attendanceRows = [];

        foreach ($months as [$year, $month]) {
            $start = Carbon::createFromDate($year, $month, 1)->startOfDay();
            $end = $start->copy()->endOfMonth()->startOfDay();
            $period = CarbonPeriod::create($start, $end);

            foreach ($employees as $idx => $emp) {
                // Leave YHS10118 (newest probation) without Nov attendance to demonstrate honest PENDING ASSESSMENT
                $skipNovAttendance = $emp->employee_code === 'YHS10118' && $month === 11;

                foreach ($period as $day) {
                    if ($emp->join_date && $day->lt($emp->join_date->startOfDay())) {
                        continue;
                    }

                    $isWorkingDay = ! $day->isWeekend();
                    $dateStr = $day->toDateString();

                    $scheduleRows[] = [
                        'employee_id' => $emp->id,
                        'work_date' => $dateStr,
                        'shift_code' => 'SHIFT-1',
                        'scheduled_start' => '07:30:00',
                        'scheduled_end' => '16:30:00',
                        'scheduled_minutes' => $isWorkingDay ? 480 : 0,
                        'break_minutes' => $isWorkingDay ? 60 : 0,
                        'is_working_day' => $isWorkingDay,
                        'source' => 'shift_generator',
                        'created_by' => $actorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if (! $isWorkingDay || $skipNovAttendance) {
                        continue;
                    }

                    // Deterministic realistic attendance profiles across roster
                    $dayNum = (int) $day->day;
                    $status = AttendanceStatus::PRESENT->value;
                    $clockIn = '07:22:00';
                    $clockOut = '16:35:00';
                    $lateMin = 0;
                    $earlyMin = 0;
                    $workMin = 480;

                    if ($emp->employee_code === 'YHS10103' && in_array($dayNum, [5, 12, 19], true)) {
                        // Rina Marlina: 3 late arrivals
                        $status = AttendanceStatus::LATE->value;
                        $clockIn = '07:48:00';
                        $lateMin = 18;
                        $workMin = 462;
                    } elseif ($emp->employee_code === 'YHS10106' && $dayNum === 10 && $month === 11) {
                        // Fajar Nugroho: 1 unexcused absent in Nov
                        $status = AttendanceStatus::UNEXCUSED_ABSENT->value;
                        $clockIn = null;
                        $clockOut = null;
                        $workMin = 0;
                    } elseif ($emp->employee_code === 'YHS10106' && in_array($dayNum, [4, 17], true)) {
                        // Fajar Nugroho: 2 late days
                        $status = AttendanceStatus::LATE->value;
                        $clockIn = '07:55:00';
                        $lateMin = 25;
                        $workMin = 455;
                    } elseif ($emp->employee_code === 'YHS10108' && $dayNum === 18 && $month === 11) {
                        // Taufik Rahman: 1 early leave (working hour compliance impact)
                        $clockOut = '14:30:00';
                        $earlyMin = 120;
                        $workMin = 360;
                    } elseif (($idx % 5 === 2) && $dayNum === 9) {
                        // Occasional 1 minor late day
                        $status = AttendanceStatus::LATE->value;
                        $clockIn = '07:42:00';
                        $lateMin = 12;
                        $workMin = 468;
                    }

                    $attendanceRows[] = [
                        'employee_id' => $emp->id,
                        'attendance_date' => $dateStr,
                        'clock_in' => $clockIn,
                        'clock_out' => $clockOut,
                        'late_minutes' => $lateMin,
                        'early_leave_minutes' => $earlyMin,
                        'actual_work_minutes' => $workMin,
                        'status' => $status,
                        'fingerprint_device_id' => $emp->work_location_id === 1 ? 'FP-PLANT1-GATE-A' : 'FP-PLANT2-GATE-B',
                        'source' => 'fingerprint_import',
                        'raw_payload' => json_encode(['device' => 'ZKTeco-G3', 'verified' => true]),
                        'is_locked' => false,
                        'notes' => null,
                        'recorded_by' => $actorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        foreach (array_chunk($scheduleRows, 250) as $chunk) {
            AttendanceSchedule::query()->insert($chunk);
        }
        foreach (array_chunk($attendanceRows, 250) as $chunk) {
            AttendanceRecord::query()->insert($chunk);
        }

        // Official Approved Leaves (proving zero penalty on Attendance & Working Hour Compliance)
        $ani = Employee::query()->where('employee_code', 'YHS12345')->first();
        if ($ani) {
            $hrdService->createLeaveRecord($ani, [
                'leave_type' => LeaveType::SICK_DOCTOR,
                'start_date' => '2026-11-11',
                'end_date' => '2026-11-12',
                'reason' => 'Rawat jalan demam sesuai surat keterangan dokter klinik perusahaan.',
                'approval_notes' => 'Surat dokter terverifikasi — dikecualikan dari penalti absensi.',
            ], null, true, $hrdManager?->id);
        }

        $dedi = Employee::query()->where('employee_code', 'YHS10102')->first();
        if ($dedi) {
            $hrdService->createLeaveRecord($dedi, [
                'leave_type' => LeaveType::ANNUAL,
                'start_date' => '2026-11-16',
                'end_date' => '2026-11-17',
                'reason' => 'Pengambilan hak cuti tahunan resmi.',
                'approval_notes' => 'Disetujui sesuai kuota cuti tahunan.',
            ], null, true, $hrdManager?->id);
        }

        $mega = Employee::query()->where('employee_code', 'YHS10109')->first();
        if ($mega) {
            $hrdService->createLeaveRecord($mega, [
                'leave_type' => LeaveType::ANNUAL,
                'start_date' => '2026-12-07',
                'end_date' => '2026-12-08',
                'reason' => 'Pengajuan cuti tahunan untuk keperluan keluarga (menunggu persetujuan).',
            ], null, false, $hrdAdmin?->id);
        }

        // Official Disciplinary Records (1 active SP1, 1 active regulation violation, 1 expired SP1 from 2024)
        $fajar = Employee::query()->where('employee_code', 'YHS10106')->first();
        if ($fajar) {
            $hrdService->issueDisciplinaryRecord($fajar, [
                'letter_type' => DisciplinaryLetterType::SP1,
                'letter_number' => 'SP1/YHS/2026/11/004',
                'issued_date' => '2026-11-11',
                'valid_until' => '2027-05-11',
                'violation_category' => 'Ketidakhadiran Tanpa Keterangan',
                'description' => 'Tidak hadir kerja tanpa pemberitahuan resmi pada 10 November 2026.',
                'status' => DisciplinaryStatus::ACTIVE,
            ], null, $hrdManager?->id);
        }

        $taufik = Employee::query()->where('employee_code', 'YHS10108')->first();
        if ($taufik) {
            $hrdService->issueDisciplinaryRecord($taufik, [
                'letter_type' => DisciplinaryLetterType::REGULATION_VIOLATION,
                'letter_number' => 'BAP/YHS/2026/11/012',
                'issued_date' => '2026-11-18',
                'valid_until' => '2027-02-18',
                'violation_category' => 'Kepatuhan Jam Kerja & Akses Area',
                'description' => 'Meninggalkan area kerja sebelum jam pulang tanpa izin supervisor.',
                'status' => DisciplinaryStatus::ACTIVE,
            ], null, $hrdManager?->id);
        }

        // Expired historical SP from 2024 on Dedi -> proves expired SP has ZERO penalty in 2026!
        if ($dedi) {
            $hrdService->issueDisciplinaryRecord($dedi, [
                'letter_type' => DisciplinaryLetterType::SP1,
                'letter_number' => 'SP1/YHS/2024/02/001',
                'issued_date' => '2024-02-01',
                'valid_until' => '2024-08-01',
                'violation_category' => 'Keterlambatan Berulang (Histori)',
                'description' => 'Masa berlaku telah berakhir pada Agustus 2024; tidak lagi memotong skor periode 2026.',
                'status' => DisciplinaryStatus::EXPIRED,
            ], null, $hrdManager?->id);
        }

        // Mandatory Trainings across active employees for Nov 2026
        foreach ($employees as $idx => $emp) {
            if ($emp->employee_code === 'YHS10118') {
                continue;
            }

            $isIncomplete = in_array($emp->employee_code, ['YHS10106', 'YHS10108'], true);

            $hrdService->saveTrainingRecord($emp, [
                'training_code' => 'TRN-SOP-2026-11',
                'training_name' => 'Penyegaran SOP Kualitas & Keselamatan Garment 2026',
                'category' => TrainingCategory::SOP,
                'scheduled_date' => '2026-11-05',
                'completed_date' => $isIncomplete ? null : '2026-11-06',
                'is_mandatory' => true,
                'completion_status' => $isIncomplete ? TrainingCompletionStatus::ASSIGNED : TrainingCompletionStatus::COMPLETED,
                'score' => $isIncomplete ? null : (88 + ($idx % 12)),
                'notes' => $isIncomplete ? 'Belum menghadiri sesi susulan.' : 'Lulus evaluasi praktik & pemahaman SOP.',
            ], null, $hrdAdmin?->id);
        }

        // Seed core administrative documents (KTP, KK, Ijazah) for representative employees so HRD-ADM reflects real completeness
        $sampleDocContent = '%PDF-1.4 EPMS Verified Administrative Placeholder';
        foreach ($employees->take(12) as $idx => $emp) {
            $typesToSeed = $idx < 8
                ? [DocumentType::KTP, DocumentType::KK, DocumentType::IJAZAH]
                : [DocumentType::KTP, DocumentType::KK];

            foreach ($typesToSeed as $docType) {
                $path = "employees/documents/{$emp->id}/seed_{$docType->value}.pdf";
                Storage::disk('local')->put($path, $sampleDocContent);

                EmployeeDocument::query()->firstOrCreate(
                    [
                        'employee_id' => $emp->id,
                        'document_type' => $docType->value,
                    ],
                    [
                        'title' => "{$docType->label()} — {$emp->full_name}",
                        'document_number' => "{$emp->employee_code}-".strtoupper($docType->value),
                        'file_path' => $path,
                        'original_filename' => "{$emp->employee_code}_{$docType->value}.pdf",
                        'mime_type' => 'application/pdf',
                        'file_size' => strlen($sampleDocContent),
                        'issued_date' => $emp->join_date->toDateString(),
                        'uploaded_by' => $actorId,
                        'notes' => 'Arsip administrasi terverifikasi HRD.',
                    ]
                );
            }
        }
    }
}
