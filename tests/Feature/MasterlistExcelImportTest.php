<?php

namespace Tests\Feature;

use App\Livewire\Employees\EmployeeIndex;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\MasterlistExcelImportService;
use App\Modules\Governance\Models\AuditLog;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class MasterlistExcelImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
        ]);
    }

    public function test_masterlist_excel_importer_handles_active_exited_rehire_ktp_and_idempotent_reupload(): void
    {
        $hrd = User::factory()->create(['is_active' => true]);
        $hrd->assignRole('HRD Admin');
        $this->actingAs($hrd);

        $tmpPath = storage_path('framework/testing/test-masterlist.xlsx');
        @mkdir(dirname($tmpPath), 0777, true);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('ALL');

        $sheet->fromArray(['date :', 46357, 'Masterlist of Employment DECEMBER 2026'], null, 'A1');
        $sheet->fromArray([
            'No', 'NIK', 'Nama', 'Dept', 'Jabatan', 'Status', 'Duty kind', 'Tgl Masuk', 'JK',
            'PTKP', 'Status', 'Tgl Keluar', 'Alasan Keluar', 'Paklaring', 'Habis Kontrak',
            'No. NPWP', 'Tempat', 'Tgl Lahir', 'Usia', 'Alamat', 'No. Rekening', 'BPJS TK',
            'BPJS KS', 'PENDIDIKAN', 'NO KTP', 'NO KK', 'NAMA IBU KANDUNG', 'NO. KONTAK', 'ALAMAT EMAIL',
        ], null, 'A2');

        // Row 3: Active All-in Staff
        $sheet->fromArray([
            1, 'YHS6698', 'Dedi Syaifullah', 'Office', 'Mgr. Personalia', 'Kerja', 'All-in', 41743, 'L',
            'K2', 'K', null, null, null, null, null, 'Belinyu', 30614, '43 thn', 'Kp. Dayeuh', null, null,
            null, 'S1', '1901022510830002', null, null, '081328725675', 'dd_syaifullah@yahoo.com',
        ], null, 'A3');

        // Row 4: Exited Operator (no email)
        $sheet->fromArray([
            2, 'YHS6784', 'Erviana', 'Sewing. L20', 'Operator', 'Keluar', 'Kontrak', 41764, 'P',
            'TK', 'TK', 42982, 'Habis Kontrak', null, 42859, null, 'Sukabumi', 33429, '35 thn', 'Kp. Batu Asih', null, null,
            null, 'SMP', '3202112703940001', null, null, '081200001111', '',
        ], null, 'A4');

        // Row 5: Re-hired Active Operator with SAME KTP as Row 4, NO email!
        $sheet->fromArray([
            3, 'YHS19999', 'Erviana', 'Sewing. L06', 'Operator', 'Kerja', 'Kontrak', 45300, 'P',
            'TK', 'TK', null, null, null, 46400, null, 'Sukabumi', 33429, '35 thn', 'Kp. Batu Asih', null, null,
            null, 'SMP', '3202112703940001', null, null, '081200001111', '',
        ], null, 'A5');

        // Row 6: Active Security Officer (must land directly in Department 'Security' with NO section/divisi!)
        $sheet->fromArray([
            4, 'YHS19100', 'Budi Santoso', 'Security', 'Security', 'Kerja', 'Kontrak', 45400, 'L',
            'K1', 'K', null, null, null, 46500, null, 'Sukabumi', 33000, '36 thn', 'Kp. Cicurug', null, null,
            null, 'SMA', '3202111203900009', null, null, '081200009999', '',
        ], null, 'A6');

        // Row 7: Office staff -> must be 'Office' (NOT Office / Administrasi)
        $sheet->fromArray([
            5, 'YHS19101', 'Rina Accounting', 'Office', 'Accounting', 'Kerja', 'All-in', 45400, 'P',
            'TK', 'TK', null, null, null, null, null, 'Sukabumi', 34000, '33 thn', 'Sukabumi', null, null,
            null, 'S1', '3202111203910001', null, null, '081200008881', 'rina@ptyhs.com',
        ], null, 'A7');

        // Row 8: Maintenance -> separated into 'Maintenance' (MTC)
        $sheet->fromArray([
            6, 'YHS19102', 'Agus Maintenance', 'Maintenance', 'Maintenance', 'Kerja', 'Kontrak', 45400, 'L',
            'K1', 'K', null, null, null, 46500, null, 'Sukabumi', 33500, '34 thn', 'Sukabumi', null, null,
            null, 'SMK', '3202111203910002', null, null, '081200008882', '',
        ], null, 'A8');

        // Row 9: Mekanik -> separated into 'Mekanik' (MEK)
        $sheet->fromArray([
            7, 'YHS19103', 'Dadan Mekanik', 'Mekanik', 'Chief Mekanik', 'Kerja', 'All-in', 45400, 'L',
            'K2', 'K', null, null, null, null, null, 'Sukabumi', 33200, '35 thn', 'Sukabumi', null, null,
            null, 'SMK', '3202111203910003', null, null, '081200008883', '',
        ], null, 'A9');

        (new Xlsx($spreadsheet))->save($tmpPath);

        $service = app(MasterlistExcelImportService::class);
        $first = $service->importFromPath($tmpPath, 'MASTERLIST.xlsx', true, $hrd->id);

        $this->assertSame(7, $first['total_read']);
        $this->assertSame(7, $first['created']);
        $this->assertSame(0, $first['updated']);
        $this->assertSame(6, $first['active_imported']);
        $this->assertSame(1, $first['exited_imported']);

        $dedi = Employee::query()->where('employee_code', 'YHS6698')->firstOrFail();
        $this->assertSame(EmploymentStatus::ACTIVE, $dedi->employment_status);
        $this->assertSame(EmploymentType::PKWTT, $dedi->employment_type);
        $this->assertSame('HRD', $dedi->department->code);
        $this->assertNull($dedi->section_id);

        $exited = Employee::query()->where('employee_code', 'YHS6784')->firstOrFail();
        $this->assertSame(EmploymentStatus::RESIGNED, $exited->employment_status);
        $this->assertSame('SEW-L20', $exited->department->code);
        $this->assertNull($exited->section_id);
        $this->assertSame(2, $exited->movements()->count()); // hiring + exit status_change

        $rehired = Employee::query()->where('employee_code', 'YHS19999')->firstOrFail();
        $this->assertSame(EmploymentStatus::ACTIVE, $rehired->employment_status);
        $this->assertSame('SEW-L06', $rehired->department->code);
        $this->assertNull($rehired->section_id);
        $this->assertSame('3202112703940001', $rehired->nik); // Same KTP allowed on rehire!
        $this->assertNull($rehired->email); // Shop-floor operator with no email

        $security = Employee::query()->where('employee_code', 'YHS19100')->firstOrFail();
        $this->assertSame('SEC', $security->department->code);
        $this->assertSame('Security', $security->department->name);
        $this->assertNull($security->section_id);

        $office = Employee::query()->where('employee_code', 'YHS19101')->firstOrFail();
        $this->assertSame('OFF', $office->department->code);
        $this->assertSame('Office', $office->department->name);

        $maintenance = Employee::query()->where('employee_code', 'YHS19102')->firstOrFail();
        $this->assertSame('MTC', $maintenance->department->code);
        $this->assertSame('Maintenance', $maintenance->department->name);

        $mekanik = Employee::query()->where('employee_code', 'YHS19103')->firstOrFail();
        $this->assertSame('MEK', $mekanik->department->code);
        $this->assertSame('Mekanik', $mekanik->department->name);

        // Idempotent second upload via Livewire modal updates all 7 without creating duplicates
        $uploaded = UploadedFile::fake()->createWithContent('MASTERLIST.xlsx', (string) file_get_contents($tmpPath));

        Livewire::actingAs($hrd)
            ->test(EmployeeIndex::class)
            ->call('openMasterlistImportModal')
            ->set('masterlist_file', $uploaded)
            ->set('import_include_exited', true)
            ->call('runMasterlistImport')
            ->assertHasNoErrors();

        $this->assertSame(7, Employee::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'masterlist_excel_imported')->exists());

        @unlink($tmpPath);
    }
}
