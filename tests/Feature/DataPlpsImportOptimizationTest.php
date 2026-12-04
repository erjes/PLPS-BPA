<?php

namespace Tests\Feature;

use App\Imports\SpreadsheetRowStore;
use App\Models\Admin;
use App\Models\Fakultas;
use App\Models\ImportHistory;
use App\Models\Kegiatan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DataPlpsImportOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['FTE', 'FRI', 'FIF', 'FEB', 'FKS', 'FIK', 'FIT', 'TUP', 'TUS'] as $fak) {
            Fakultas::create(['nama_fakultas' => $fak]);
        }

        $this->admin = Admin::create([
            'username' => 'tester',
            'email' => 'tester@example.com',
            'password' => Hash::make('Password!1'),
            'role' => 'admin',
        ]);
    }

    private function createTestXlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        $header = [
            'Program', 'Sub Program', 'Fakultas', 'Program Studi', 'NIM',
            'Nama Mahasiswa', 'Tahun Ajaran', 'Semester', 'Semester TA',
            'Program Kegiatan', 'Penyelenggara', 'Mitra', 'Dosen Pembimbing', 'Jumlah SKS',
        ];
        $sheet->fromArray($header, null, 'A1');

        foreach ($rows as $idx => $row) {
            $sheet->fromArray($row, null, 'A'.($idx + 2), true);
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'plps_test_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpFile);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile(
            $tmpFile,
            'test_import.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    public function test_chunked_validate_is_read_only_and_import_bulk_inserts_with_idempotent_retry(): void
    {
        $rows = [
            ['Magang', 'Magang Industri', 'FIF', 'S1 Informatika', '1301220001', 'Budi Santoso', '2024/2025', 'GANJIL', '2024/2025 S1', 'Software Dev', 'Eksternal', 'PT Telkom', 'Dr. Andi', 20],
            ['Kegiatan Wirausaha', 'WRAP', 'FKB', 'S1 Ilmu Komunikasi', '1501220002', 'Siti Aminah', '2024/2025', 'GENAP', '2024/2025 S2', '', 'Internal', 'Direktorat Akademik', '', 0],
            ['Magang', 'Magang Industri', 'FIF', 'S1 Informatika', '1301220003', 'Rizky Pratama', '2024/2025', 'GANJIL', '2024/2025 S1', 'Data Analyst', 'Eksternal', 'PT Telkom', 'Dr. Andi', 12],
        ];

        $file = $this->createTestXlsx($rows);

        // Step 1: Upload
        $uploadRes = $this->actingAs($this->admin, 'admin')
            ->postJson(route('input.upload'), ['file' => $file]);

        $uploadRes->assertOk()
            ->assertJson([
                'success' => true,
                'total_rows' => 3,
            ]);

        $tempPath = $uploadRes->json('temp_path');
        $this->assertTrue(Storage::exists($tempPath));
        $this->assertTrue(Storage::exists(SpreadsheetRowStore::ndjsonRelativePath($tempPath)));

        // Step 2: Validate in 2 chunks (limit=2)
        $val1 = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'validate',
            'offset' => 2,
            'limit' => 2,
        ]);
        $val1->assertOk()->assertJson(['success' => true, 'errors' => [], 'valid_count' => 2]);

        $val2 = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'validate',
            'offset' => 4,
            'limit' => 2,
        ]);
        $val2->assertOk()->assertJson(['success' => true, 'errors' => [], 'valid_count' => 1]);

        // Assert strictly read-only during validation (zero DB writes!)
        $this->assertDatabaseCount('data_plps', 0);
        $this->assertDatabaseCount('mahasiswas', 0);
        $this->assertDatabaseCount('programs', 0);
        $this->assertDatabaseCount('sub_programs', 0);
        $this->assertDatabaseCount('prodis', 0);
        $this->assertDatabaseCount('kegiatans', 0);
        $this->assertDatabaseCount('mitras', 0);
        $this->assertNull(session('import_processed_keys'));

        // Step 3: Confirm preview page works
        $confirmPage = $this->actingAs($this->admin, 'admin')->get(route('input.confirm.show'));
        $confirmPage->assertOk();
        $confirmPage->assertSee('Budi Santoso');
        $confirmPage->assertSee('Siti Aminah');

        // Step 4: Import chunk 1
        $imp1 = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'import',
            'offset' => 2,
            'limit' => 2,
        ]);
        $imp1->assertOk()->assertJson(['success' => true, 'valid_count' => 2]);
        $this->assertDatabaseCount('data_plps', 2);

        // Simulate network retry on already-committed chunk 1 -> must be idempotent!
        $imp1Retry = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'import',
            'offset' => 2,
            'limit' => 2,
        ]);
        $imp1Retry->assertOk()->assertJson(['success' => true, 'already_processed' => true]);
        $this->assertDatabaseCount('data_plps', 2);

        // Step 5: Import chunk 2 (final chunk)
        $imp2 = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'import',
            'offset' => 4,
            'limit' => 2,
        ]);
        $imp2->assertOk()->assertJson(['success' => true, 'valid_count' => 1]);

        // Simulate retry on final chunk after cleanup -> must also succeed idempotently!
        $imp2Retry = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'import',
            'offset' => 4,
            'limit' => 2,
        ]);
        $imp2Retry->assertOk()->assertJson(['success' => true, 'already_processed' => true]);

        // Assert all DB records & normalizations
        $this->assertDatabaseCount('data_plps', 3);
        $this->assertDatabaseCount('mahasiswas', 3);
        $this->assertDatabaseCount('programs', 2);
        $this->assertDatabaseCount('sub_programs', 2);
        $this->assertDatabaseCount('prodis', 2);
        $this->assertDatabaseCount('kegiatans', 2);
        $this->assertDatabaseCount('mitras', 2);
        $this->assertDatabaseCount('import_histories', 1);

        // Verify FKB normalized to FKS, SKS=0 saved, nullable kegiatan saved
        $fksId = Fakultas::where('nama_fakultas', 'FKS')->value('id');
        $this->assertDatabaseHas('prodis', ['nama_prodi' => 'S1 Ilmu Komunikasi', 'fakultas_id' => $fksId]);
        $this->assertDatabaseHas('data_plps', [
            'nim' => '1501220002',
            'sks' => 0,
            'kegiatan_id' => null,
            'dosen_pembimbing' => null,
        ]);

        // Verify ImportHistory & temp file cleanup
        $this->assertEquals(3, ImportHistory::first()->rows_count);
        $this->assertFalse(Storage::exists($tempPath));
        $this->assertFalse(Storage::exists(SpreadsheetRowStore::ndjsonRelativePath($tempPath)));
        $this->assertFalse(Storage::exists(SpreadsheetRowStore::stateRelativePath($tempPath)));
    }

    public function test_detects_cross_chunk_duplicates_accurately(): void
    {
        $rows = [
            ['Magang', 'Magang Industri', 'FIF', 'S1 Informatika', '1301220001', 'Budi Santoso', '2024/2025', 'GANJIL', '2024/2025 S1', 'Dev', 'Eksternal', 'PT A', 'Dosen A', 20],
            ['Magang', 'Magang Industri', 'FIF', 'S1 Informatika', '1301220002', 'Ani', '2024/2025', 'GANJIL', '2024/2025 S1', 'Dev', 'Eksternal', 'PT A', 'Dosen A', 20],
            ['magang', 'Magang Industri', 'FIF', 'S1 Informatika', '1301220001', 'Budi Santoso', '2024/2025', 'GANJIL', '2024/2025 S1', 'Dev', 'Eksternal', 'PT A', 'Dosen A', 20],
        ];

        $file = $this->createTestXlsx($rows);
        $uploadRes = $this->actingAs($this->admin, 'admin')->postJson(route('input.upload'), ['file' => $file]);
        $tempPath = $uploadRes->json('temp_path');

        $val1 = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'validate',
            'offset' => 2,
            'limit' => 2,
        ]);
        $val1->assertOk()->assertJson(['success' => true, 'errors' => []]);

        $val2 = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => $tempPath,
            'mode' => 'validate',
            'offset' => 4,
            'limit' => 2,
        ]);
        $val2->assertOk()->assertJson(['success' => true]);
        $errors = $val2->json('errors');
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Baris 4:', $errors[0]);
        $this->assertStringContainsString('baris ke-2', $errors[0]);

        SpreadsheetRowStore::cleanup($tempPath);
    }

    public function test_rejects_unsafe_temp_path(): void
    {
        $res = $this->actingAs($this->admin, 'admin')->postJson(route('input.process-chunk'), [
            'temp_path' => '../.env',
            'mode' => 'validate',
            'offset' => 2,
            'limit' => 100,
        ]);

        $res->assertStatus(400)->assertJson(['success' => false]);
    }
}
