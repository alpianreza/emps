<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $metadata['report_title'] }} — {{ $metadata['company_name'] }}</title>
    <style>
        @page { margin: 16mm 14mm 18mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; line-height: 1.4; }
        .header-table { width: 100%; border-bottom: 2px solid #0f172a; padding-bottom: 8px; margin-bottom: 10px; }
        .header-table td { vertical-align: middle; }
        .logo { height: 34px; }
        .company-name { font-size: 13px; font-weight: bold; color: #0f172a; }
        .report-title { font-size: 11px; font-weight: bold; color: #1e3a8a; margin-top: 2px; }
        .report-code { font-size: 8px; color: #475569; font-family: DejaVu Sans Mono, monospace; }
        .meta-box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 4px; padding: 6px 8px; margin-bottom: 12px; }
        .meta-table { width: 100%; border-collapse: collapse; font-size: 8px; }
        .meta-table td { padding: 2px 4px; vertical-align: top; }
        .meta-label { font-weight: bold; color: #475569; width: 18%; }
        .meta-val { color: #0f172a; width: 32%; }
        h2.section-title { font-size: 10px; font-weight: bold; color: #0f172a; background: #f1f5f9; border-left: 3px solid #0f172a; padding: 4px 8px; margin: 12px 0 6px 0; text-transform: uppercase; letter-spacing: 0.3px; }
        table.data-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; font-size: 8px; }
        table.data-table th { background: #0f172a; color: #ffffff; text-align: left; padding: 5px 6px; font-weight: bold; border: 1px solid #0f172a; }
        table.data-table td { padding: 4px 6px; border: 1px solid #e2e8f0; vertical-align: top; }
        table.data-table tr:nth-child(even) td { background: #f8fafc; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .mono { font-family: DejaVu Sans Mono, monospace; }
        .bold { font-weight: bold; }
        .kpi-grid { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 10px -6px; }
        .kpi-card { border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 8px; border-radius: 4px; }
        .kpi-label { font-size: 7.5px; text-transform: uppercase; color: #64748b; }
        .kpi-value { font-size: 14px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .kpi-sub { font-size: 7.5px; color: #475569; margin-top: 2px; }
        .badge { display: inline-block; padding: 1px 5px; border-radius: 3px; font-size: 7.5px; font-weight: bold; }
        .badge-green { background: #dcfce7; color: #166534; }
        .badge-blue { background: #dbeafe; color: #1e40af; }
        .badge-amber { background: #fef3c7; color: #92400e; }
        .badge-red { background: #fee2e2; color: #991b1b; }
        .badge-slate { background: #f1f5f9; color: #334155; }
        .footer { position: fixed; bottom: -10mm; left: 0; right: 0; border-top: 1px solid #cbd5e1; padding-top: 4px; font-size: 7.5px; color: #64748b; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td style="width: 68%;">
                <div class="company-name">{{ $metadata['company_name'] }}</div>
                <div class="report-title">{{ $metadata['report_title'] }}</div>
                <div class="report-code">Employee Performance Management System (EPMS) · Kode Laporan: {{ $metadata['report_code'] }}</div>
            </td>
            <td style="width: 32%; text-align: right;">
                @if (! empty($metadata['logo_data_uri']))
                    <img src="{{ $metadata['logo_data_uri'] }}" alt="YHS Logo" class="logo">
                @endif
            </td>
        </tr>
    </table>

    <div class="meta-box">
        <table class="meta-table">
            <tr>
                <td class="meta-label">Periode Kalkulasi</td>
                <td class="meta-val">{{ $metadata['period_label'] }}</td>
                <td class="meta-label">Dicetak Pada</td>
                <td class="meta-val">{{ $metadata['generated_at'] }}</td>
            </tr>
            <tr>
                <td class="meta-label">Sumber Data</td>
                <td class="meta-val">{{ $metadata['data_sources'] }}</td>
                <td class="meta-label">Dicetak Oleh</td>
                <td class="meta-val">{{ $metadata['generated_by'] }}</td>
            </tr>
            <tr>
                <td class="meta-label">Snapshot SHA-256</td>
                <td class="meta-val mono">{{ $metadata['snapshot_reference'] }}</td>
                <td class="meta-label">Versi Rumus</td>
                <td class="meta-val">{{ $metadata['formula_versions'] }}</td>
            </tr>
        </table>
    </div>

    @yield('content')

    <div class="footer">
        <table style="width: 100%;">
            <tr>
                <td>{{ $metadata['company_name'] }} — EPMS Resmi &amp; Terverifikasi · <strong>THE SYSTEM MEASURES. DATA PROVES. MANAGEMENT DECIDES.</strong></td>
                <td style="text-align: right;">Dokumen rahasia internal perusahaan</td>
            </tr>
        </table>
    </div>
</body>
</html>
