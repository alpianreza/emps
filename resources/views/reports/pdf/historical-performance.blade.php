@extends('reports.pdf.layout')

@section('content')
    <h2 class="section-title">Rekapitulasi Histori Kinerja Multi-Tahun (Pembobotan Otomatis 50% / 30% / 20%)</h2>
    <table class="data-table">
        <thead>
            <tr>
                <th>NIK</th>
                <th>Nama Karyawan</th>
                <th>Departemen &amp; Jabatan</th>
                <th>Skema Bobot</th>
                @foreach ($years as $yr)
                    <th class="text-right">{{ $yr }}</th>
                @endforeach
                <th class="text-right">Kumulatif</th>
                <th>Tren</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="mono">{{ $row['nik'] }}</td>
                    <td class="bold">{{ $row['name'] }}</td>
                    <td>{{ $row['department'] }} · {{ $row['position'] }}</td>
                    <td>{{ $row['weighting_scheme'] }}</td>
                    @foreach ($years as $yr)
                        <td class="text-right mono">{{ $row['year_scores'][$yr] ?? '—' }}</td>
                    @endforeach
                    <td class="text-right mono bold">{{ $row['cumulative_score'] }}</td>
                    <td><span class="badge badge-slate">{{ $row['trend'] }}</span></td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ 6 + count($years) }}" class="text-center">Belum ada arsip histori kinerja multi-tahun.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endsection
