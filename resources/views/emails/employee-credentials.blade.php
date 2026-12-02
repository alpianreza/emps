<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Akses Login EPMS — PT YoungHyun Star</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background-color: #f8fafc; color: #0f172a; margin: 0; padding: 32px 16px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden;">
        <div style="background: #0f172a; padding: 24px 28px; color: #ffffff;">
            <p style="margin: 0; font-size: 12px; letter-spacing: 0.08em; text-transform: uppercase; color: #93c5fd;">PT YoungHyun Star</p>
            <h1 style="margin: 6px 0 0; font-size: 20px; font-weight: 600;">Informasi Akses Akun EPMS</h1>
        </div>

        <div style="padding: 28px;">
            <p style="margin: 0 0 14px; font-size: 14px; line-height: 1.6;">
                Yth. <strong>{{ $employee->full_name }}</strong>,
            </p>
            <p style="margin: 0 0 20px; font-size: 14px; line-height: 1.6; color: #334155;">
                Departemen HRD <strong>PT YoungHyun Star</strong> telah membuatkan / mengatur ulang akses login Anda ke sistem <strong>EPMS (Employee Performance Management System)</strong>. Gunakan kredensial di bawah ini untuk masuk ke portal karyawan:
            </p>

            <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px 20px; margin-bottom: 20px;">
                <table style="width: 100%; font-size: 14px; border-collapse: collapse;">
                    <tr>
                        <td style="padding: 6px 0; color: #64748b; width: 42%;">NIK Login Karyawan</td>
                        <td style="padding: 6px 0; font-family: monospace; font-weight: 700; color: #0f172a;">{{ $nikLogin }}</td>
                    </tr>
                    <tr>
                        <td style="padding: 6px 0; color: #64748b;">Email Perusahaan</td>
                        <td style="padding: 6px 0; font-family: monospace; color: #0f172a;">{{ $employee->email }}</td>
                    </tr>
                    <tr>
                        <td style="padding: 6px 0; color: #64748b;">Kata Sandi Sementara</td>
                        <td style="padding: 6px 0; font-family: monospace; font-size: 16px; font-weight: 700; color: #1d4ed8;">{{ $plainPassword }}</td>
                    </tr>
                </table>
            </div>

            <p style="margin: 0 0 22px; text-align: center;">
                <a href="{{ url('/login') }}" style="display: inline-block; background: #0f172a; color: #ffffff; text-decoration: none; font-size: 14px; font-weight: 600; padding: 11px 22px; border-radius: 8px;">
                    Masuk ke Portal EPMS
                </a>
            </p>

            <p style="margin: 0; font-size: 12px; line-height: 1.6; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 16px;">
                Demi keamanan akun, mohon segera ubah kata sandi Anda setelah berhasil masuk. Jangan membagikan kata sandi kepada pihak mana pun.
            </p>
        </div>
    </div>
</body>
</html>
