@extends('reports.pdf.layout')

@section('content')
    @php
        $emp = $dossier['employee'];
        $res = $dossier['assessment_result'];
        $hist = $dossier['historical_summary'];
        $rec = $dossier['recommendation'];
        $qc = $dossier['qc_summary'];
        $hse5s = $dossier['hse_five_s_summary'];
        $peer = $dossier['peer_ranking_snapshot'];
    @endphp

    <h2 class="section-title">1. Profil Pokok &amp; Penempatan Karyawan</h2>
    <table class="data-table">
        <tr>
            <td class="bold" style="width: 20%;">Nama Lengkap</td>
            <td style="width: 30%;">{{ $emp->full_name }}</td>
            <td class="bold" style="width: 20%;">NIK / ID Karyawan</td>
            <td class="mono" style="width: 30%;">{{ $emp->employee_code }} / {{ $emp->nik }}</td>
        </tr>
        <tr>
            <td class="bold">Departemen / Bagian</td>
            <td>{{ $emp->department->name }}{{ $emp->section ? ' / '.$emp->section->name : '' }}</td>
            <td class="bold">Jabatan &amp; Keluarga KPI</td>
            <td>{{ $emp->position->name }} ({{ $emp->position->job_family }})</td>
        </tr>
        <tr>
            <td class="bold">Status &amp; Tipe Kerja</td>
            <td>{{ $emp->employment_status->label() }} · {{ $emp->employment_type->label() }}</td>
            <td class="bold">Tanggal Bergabung</td>
            <td>{{ $emp->join_date->format('d M Y') }} ({{ $emp->tenureDescription() }})</td>
        </tr>
        <tr>
            <td class="bold">Kontrak Aktif</td>
            <td>{{ $emp->contract_start?->format('d M Y') ?? '-' }} s/d {{ $emp->contract_end?->format('d M Y') ?? 'Tetap (PKWTT)' }}</td>
            <td class="bold">Atasan &amp; Lokasi</td>
            <td>{{ $emp->supervisor?->full_name ?? '-' }} · {{ $emp->workLocation->name }}</td>
        </tr>
    </table>

    <table class="kpi-grid">
        <tr>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Final Score Periode</div>
                <div class="kpi-value mono">{{ $dossier['is_complete'] ? $res->formattedFinalScore() : 'PENDING' }}</div>
                <div class="kpi-sub">{{ $dossier['period']?->code ?? '-' }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Skor Kumulatif Historis</div>
                <div class="kpi-value mono">{{ $hist['has_history'] ? $hist['cumulative_score'] : '—' }}</div>
                <div class="kpi-sub">{{ $hist['has_history'] ? $hist['trend_direction']->shortLabel() : 'Belum ada riwayat' }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Peringkat Sejawat</div>
                <div class="kpi-value mono">{{ ($peer && $peer['company_rank']) ? '#'.$peer['company_rank'].' / '.$peer['company_total'] : '—' }}</div>
                <div class="kpi-sub">{{ ($peer && $peer['department_rank']) ? 'Dept #'.$peer['department_rank'].'/'.$peer['department_total'] : 'Menunggu COMPLETE' }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Status Pengangkatan Tetap</div>
                <div class="kpi-value" style="font-size: 10px;">{{ $rec ? $rec->system_recommendation->shortLabel() : $emp->employment_type->label() }}</div>
                <div class="kpi-sub">{{ $rec ? $rec->management_decision->shortLabel() : 'Belum dievaluasi' }}</div>
            </td>
        </tr>
    </table>

    <h2 class="section-title">2. Rincian 6 Sumber Penilaian &amp; Kontribusi Bobot</h2>
    <table class="data-table">
        <thead>
            <tr>
                <th>Sumber Penilaian</th>
                <th>Kelengkapan</th>
                <th class="text-right">Bobot (%)</th>
                <th class="text-right">Skor Sumber</th>
                <th class="text-right">Kontribusi</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($dossier['source_breakdown_rows'] as $row)
                <tr>
                    <td>{{ $row['label'] }}</td>
                    <td>
                        @if ($row['is_complete'])
                            <span class="badge badge-green">COMPLETE</span>
                        @elseif (! $row['is_required'])
                            <span class="badge badge-slate">TIDAK WAJIB</span>
                        @else
                            <span class="badge badge-amber">PENDING</span>
                        @endif
                    </td>
                    <td class="text-right mono">{{ $row['weight_pct'] !== null ? $row['weight_pct'].'%' : '—' }}</td>
                    <td class="text-right mono bold">{{ $row['score'] ?? '—' }}</td>
                    <td class="text-right mono">{{ $row['weighted_contribution'] ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2 class="section-title">3. Histori Kinerja Multi-Tahun &amp; Lintas Jabatan</h2>
    @if ($hist['has_history'])
        <table class="data-table">
            <thead>
                <tr>
                    <th>Tahun</th>
                    <th>Skema Bobot</th>
                    <th class="text-right">Skor Tahunan</th>
                    <th class="text-right">Bobot (%)</th>
                    <th class="text-right">Kontribusi</th>
                    <th>Jabatan &amp; Profil KPI</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($hist['timeline'] as $yr)
                    <tr>
                        <td class="bold">Tahun {{ $yr['year_index'] }} ({{ $yr['assessment_year'] }})</td>
                        <td>{{ $hist['weighting_scheme_label'] }}</td>
                        <td class="text-right mono bold">{{ $yr['average_score'] }}</td>
                        <td class="text-right mono">{{ $yr['applied_weight_pct'] }}%</td>
                        <td class="text-right mono">{{ $yr['weighted_contribution'] }}</td>
                        <td>
                            @foreach ($yr['positions_held'] as $pos)
                                {{ $pos['position'] }}{{ ! empty($pos['kpi_profile']) ? ' ['.$pos['kpi_profile'].']' : '' }}@if (! $loop->last), @endif
                            @endforeach
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p style="font-size: 8.5px; color: #64748b;">Belum terdapat arsip histori kinerja tahunan lengkap.</p>
    @endif

    <h2 class="section-title">4. Matriks Keahlian IE (L0–L4), QC, HSE, 5R &amp; Disiplin</h2>
    <table class="data-table">
        <tr>
            <td class="bold" style="width: 24%;">Kompetensi IE ({{ $dossier['skills']->count() }})</td>
            <td>
                @forelse ($dossier['skills'] as $sk)
                    <span class="badge badge-blue">{{ $sk->skillCategory?->name }}: {{ $sk->current_level->code() }}</span>
                @empty
                    Belum ada asesmen skill terverifikasi.
                @endforelse
            </td>
        </tr>
        <tr>
            <td class="bold">Kualitas QC (Periode)</td>
            <td>
                {{ $qc['inspections_count'] }} inspeksi · Qty: {{ number_format($qc['total_inspected_qty']) }} ·
                FPY: <strong>{{ $qc['fpy_rate'] !== null ? $qc['fpy_rate'].'%' : '—' }}</strong> ·
                Defect Operator: <strong>{{ $qc['operator_defect_qty'] }}</strong> ·
                Defect Eksternal (0 Penalti): {{ $qc['external_defect_qty'] }}
            </td>
        </tr>
        <tr>
            <td class="bold">Kepatuhan K3 (HSE) &amp; 5R</td>
            <td>
                Inspeksi HSE Individu: {{ $hse5s['hse_inspections_count'] }} (APD Patuh: {{ $hse5s['ppe_compliant_count'] }}) ·
                Pelanggaran K3: {{ $hse5s['violations']->count() }} ·
                Audit 5R Individu: {{ $hse5s['five_s_audits_count'] }} (Rata-rata: {{ $hse5s['five_s_pillars']['Total 5R'] ?? '—' }})
            </td>
        </tr>
        <tr>
            <td class="bold">Disiplin (SP) &amp; Pelatihan</td>
            <td>
                Catatan SP: {{ $dossier['disciplinary_records']->isEmpty() ? 'Bersih (Nihil SP)' : $dossier['disciplinary_records']->map(fn ($s) => $s->letter_type->label().' ['.$s->status->label().']')->implode('; ') }} ·
                Pelatihan Tercatat: {{ $dossier['training_records']->count() }} sesi
            </td>
        </tr>
    </table>

    <h2 class="section-title">5. Gerbang Kelayakan 6 Kriteria Pengangkatan Karyawan Tetap (PKWTT)</h2>
    @if ($rec)
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 32%;">Kriteria Kelayakan</th>
                    <th style="width: 14%;">Status</th>
                    <th>Rincian Verifikasi Sistem</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rec->eligibility_checks_json ?? [] as $chk)
                    <tr>
                        <td class="bold">{{ $chk['label'] ?? '-' }}</td>
                        <td>
                            @if ($chk['passed'] ?? false)
                                <span class="badge badge-green">LOLOS</span>
                            @else
                                <span class="badge badge-red">TIDAK LOLOS</span>
                            @endif
                        </td>
                        <td>{{ $chk['detail'] ?? '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <table class="data-table">
            <tr>
                <td class="bold" style="width: 24%;">Kategori Skor</td>
                <td style="width: 26%;">{{ $rec->score_category->label() }}</td>
                <td class="bold" style="width: 24%;">Rekomendasi Sistem</td>
                <td style="width: 26%;">{{ $rec->system_recommendation->label() }}</td>
            </tr>
            <tr>
                <td class="bold">Keputusan Manajemen</td>
                <td>{{ $rec->management_decision->label() }}</td>
                <td class="bold">Nomor SK / Catatan</td>
                <td class="mono">{{ $rec->decree_number ?? '-' }} {{ $rec->decision_notes ? '— '.$rec->decision_notes : '' }}</td>
            </tr>
        </table>
    @else
        <p style="font-size: 8.5px; color: #64748b;">Belum terdapat evaluasi pengangkatan karyawan tetap (PKWTT) pada periode terpilih.</p>
    @endif

    <h2 class="section-title">6. Histori Jabatan Immutable &amp; Kontrak Kerja</h2>
    <table class="data-table">
        <thead>
            <tr>
                <th>Tgl Efektif</th>
                <th>Jenis Pergerakan</th>
                <th>Penempatan &amp; Jabatan</th>
                <th>Tipe Kerja</th>
                <th>No. SK / Alasan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($emp->movements->take(8) as $m)
                <tr>
                    <td class="mono">{{ $m->effective_date->format('d M Y') }}</td>
                    <td>{{ $m->movement_type->label() }}</td>
                    <td>{{ $m->toPosition->name }} — {{ $m->toDepartment->name }}{{ $m->toSection ? ' / '.$m->toSection->name : '' }}</td>
                    <td>{{ $m->to_employment_type->label() }}</td>
                    <td>{{ $m->decree_number ? '['.$m->decree_number.'] ' : '' }}{{ $m->reason }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endsection
