@extends('reports.pdf.layout')

@section('content')
    <table class="kpi-grid">
        <tr>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Total Kandidat Dievaluasi</div>
                <div class="kpi-value mono">{{ $summary['total'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Lolos Gerbang 6 Kriteria</div>
                <div class="kpi-value mono" style="color: #047857;">{{ $summary['eligible'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Diblokir (Data Belum Lengkap)</div>
                <div class="kpi-value mono" style="color: #b45309;">{{ $summary['blocked_incomplete'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Disetujui Tetap (PKWTT)</div>
                <div class="kpi-value mono" style="color: #1d4ed8;">{{ $summary['approved'] }}</div>
            </td>
        </tr>
    </table>

    <h2 class="section-title">Daftar Evaluasi &amp; Rekomendasi Pengangkatan Karyawan Tetap (PKWTT)</h2>
    <table class="data-table">
        <thead>
            <tr>
                <th>NIK</th>
                <th>Nama &amp; Unit</th>
                <th class="text-right">Masa Kerja</th>
                <th class="text-right">Skor Periode</th>
                <th class="text-right">Skor Kumulatif</th>
                <th>Kelayakan 6 Kriteria</th>
                <th>Rekomendasi Sistem</th>
                <th>Keputusan Manajemen</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="mono">{{ $row['nik'] }}</td>
                    <td>
                        <span class="bold">{{ $row['name'] }}</span><br>
                        <span style="color:#64748b;">{{ $row['department'] }}{{ $row['section'] !== '—' ? ' / '.$row['section'] : '' }} · {{ $row['position'] }}</span>
                    </td>
                    <td class="text-right mono">{{ $row['tenure_months'] }} bln</td>
                    <td class="text-right mono">{{ $row['period_score'] }}</td>
                    <td class="text-right mono bold">{{ $row['cumulative_score'] }}</td>
                    <td>
                        <span class="badge {{ str_starts_with($row['eligibility_passed'], 'LOLOS') ? 'badge-green' : 'badge-amber' }}">{{ $row['eligibility_passed'] }}</span>
                        <br><span style="font-size: 7px; color:#475569;">{{ $row['failed_reasons'] }}</span>
                    </td>
                    <td>{{ $row['system_recommendation'] }}</td>
                    <td>
                        {{ $row['management_decision'] }}
                        @if ($row['decree_number'] !== '—')
                            <br><span class="mono" style="font-size: 7px;">SK: {{ $row['decree_number'] }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="text-center">Belum ada data evaluasi rekomendasi pada periode ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endsection
