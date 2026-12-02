@extends('reports.pdf.layout')

@section('content')
    <table class="kpi-grid">
        <tr>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Karyawan Diperingkat</div>
                <div class="kpi-value mono">{{ $summary['peer_count'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Pending (Dipisahkan)</div>
                <div class="kpi-value mono" style="color: #b45309;">{{ $summary['pending_count'] }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Rata-Rata Kelompok Sejawat</div>
                <div class="kpi-value mono">{{ $summary['peer_average'] ?? '—' }}</div>
            </td>
            <td class="kpi-card" style="width: 25%;">
                <div class="kpi-label">Skor Tertinggi</div>
                <div class="kpi-value mono" style="color: #047857;">{{ $summary['top_score'] ?? '—' }}</div>
            </td>
        </tr>
    </table>

    <h2 class="section-title">Peringkat Karyawan Terverifikasi (Status COMPLETE)</h2>
    <table class="data-table">
        <thead>
            <tr>
                <th>Rank</th>
                <th>NIK</th>
                <th>Nama Karyawan</th>
                <th>Departemen / Bagian / Jabatan</th>
                <th>Masa Kerja</th>
                <th class="text-right">Skor Acuan</th>
                <th class="text-right">Selisih Rata2</th>
                <th class="text-right">Persentil</th>
                <th>Kategori</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="mono bold">{{ $row['rank'] }}</td>
                    <td class="mono">{{ $row['nik'] }}</td>
                    <td class="bold">{{ $row['name'] }}</td>
                    <td>{{ $row['department'] }}{{ $row['section'] !== '—' ? ' / '.$row['section'] : '' }} · {{ $row['position'] }}</td>
                    <td>{{ $row['tenure'] }}</td>
                    <td class="text-right mono bold">{{ $row['ranking_score'] }}</td>
                    <td class="text-right mono">{{ $row['gap_to_average'] }}</td>
                    <td class="text-right mono">{{ $row['percentile'] }}</td>
                    <td><span class="badge badge-blue">{{ $row['category'] }}</span></td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="text-center">Belum ada karyawan berstatus COMPLETE pada kelompok ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if (count($pending_rows) > 0)
        <h2 class="section-title">Karyawan Pending Assessment (Tidak Dimasukkan ke Peringkat / Bukan Nilai 0)</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>NIK</th>
                    <th>Nama Karyawan</th>
                    <th>Departemen</th>
                    <th>Jabatan</th>
                    <th>Sumber Data Belum Lengkap</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($pending_rows as $p)
                    <tr>
                        <td class="mono">{{ $p['nik'] }}</td>
                        <td class="bold">{{ $p['name'] }}</td>
                        <td>{{ $p['department'] }}</td>
                        <td>{{ $p['position'] }}</td>
                        <td class="mono">{{ $p['missing_sources'] ?: 'Menunggu kalkulasi' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
