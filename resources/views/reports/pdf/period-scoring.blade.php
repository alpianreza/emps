@extends('reports.pdf.layout')

@section('content')
    <table class="kpi-grid">
        <tr>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Total Karyawan Dinilai</div>
                <div class="kpi-value mono">{{ $summary['total'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Status COMPLETE</div>
                <div class="kpi-value mono" style="color: #047857;">{{ $summary['complete'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Pending Assessment</div>
                <div class="kpi-value mono" style="color: #b45309;">{{ $summary['pending'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Rata-Rata Skor Complete</div>
                <div class="kpi-value mono">{{ $summary['average_score'] ?? '—' }}</div>
            </td>
        </tr>
    </table>

    <h2 class="section-title">Rekapitulasi Skor Penilaian Otomatis 6 Sumber</h2>
    <table class="data-table">
        <thead>
            <tr>
                <th>NIK</th>
                <th>Nama Karyawan</th>
                <th>Unit / Jabatan</th>
                <th class="text-right">HRD</th>
                <th class="text-right">Prod</th>
                <th class="text-right">QC</th>
                <th class="text-right">IE</th>
                <th class="text-right">HSE</th>
                <th class="text-right">5R</th>
                <th class="text-right">Final</th>
                <th>Status &amp; Kategori</th>
                <th>SHA-256</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="mono">{{ $row['nik'] }}</td>
                    <td class="bold">{{ $row['name'] }}</td>
                    <td>{{ $row['department'] }}{{ $row['section'] !== '—' ? ' / '.$row['section'] : '' }}<br><span style="color:#64748b;">{{ $row['position'] }}</span></td>
                    <td class="text-right mono">{{ $row['hrd_score'] }}</td>
                    <td class="text-right mono">{{ $row['production_score'] }}</td>
                    <td class="text-right mono">{{ $row['qc_score'] }}</td>
                    <td class="text-right mono">{{ $row['ie_score'] }}</td>
                    <td class="text-right mono">{{ $row['hse_score'] }}</td>
                    <td class="text-right mono">{{ $row['five_s_score'] }}</td>
                    <td class="text-right mono bold">{{ $row['final_score'] }}</td>
                    <td>
                        @if ($row['status'] === 'COMPLETE')
                            <span class="badge badge-green">{{ $row['category'] }}</span>
                        @else
                            <span class="badge badge-amber">PENDING</span>
                            @if ($row['missing_sources'] !== '')
                                <br><span style="font-size: 7px; color: #92400e;">Kurang: {{ $row['missing_sources'] }}</span>
                            @endif
                        @endif
                    </td>
                    <td class="mono" style="font-size: 7px;">{{ $row['snapshot_hash'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="12" class="text-center">Belum ada hasil penilaian pada periode ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endsection
