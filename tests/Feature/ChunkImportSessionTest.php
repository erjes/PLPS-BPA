<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DataPlps;
use App\Models\Fakultas;
use App\Models\ImportHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ChunkImportSessionTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): Admin
    {
        return Admin::create([
            'email' => 'admin@example.test',
            'username' => 'admin_test',
            'password' => bcrypt('secret123'),
            'role' => 'admin',
        ]);
    }

    private function createExcelFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $headers = [
            'Program',
            'Sub Program',
            'Fakultas',
            'Program Studi',
            'NIM',
            'Nama Mahasiswa',
            'Tahun Ajaran',
            'Semester',
            'Semester TA',
            'Program Kegiatan',
            'Penyelenggara',
            'Mitra',
            'Dosen Pembimbing',
            'Jumlah SKS',
        ];

        $sheet->fromArray($headers, null, 'A1');

        foreach ($rows as $index => $row) {
            $sheet->fromArray($row, null, 'A' . ($index + 2));
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'plps_test_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpPath);

        $spreadsheet->disconnectWorksheets();

        return new UploadedFile(
            $tmpPath,
            'test_import.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    private function makeRow(string $nim, string $nama = 'Mahasiswa Test'): array
    {
        return [
            'Magang',
            'Magang Mandiri',
            'FEB',
            'S1 Manajemen',
            $nim,
            $nama,
            '2025/2026',
            'GANJIL',
            '2025/2026 S1',
            'Digital Marketing',
            'Eksternal',
            'PT Contoh Mitra',
            'Dosen Pembimbing',
            20,
        ];
    }

    public function test_chunked_import_tracks_processed_keys_on_disk_not_in_session_and_detects_cross_chunk_duplicates(): void
    {
        Storage::fake('local');
        Fakultas::create(['nama_fakultas' => 'FEB']);
        $admin = $this->createAdmin();

        // 4 rows with a duplicate NIM across chunks (row 2 and row 5)
        $file = $this->createExcelFile([
            $this->makeRow('1401220001', 'Mahasiswa Satu'),
            $this->makeRow('1401220002', 'Mahasiswa Dua'),
            $this->makeRow('1401220003', 'Mahasiswa Tiga'),
            $this->makeRow('1401220001', 'Mahasiswa Satu Duplikat'),
        ]);

        // Seed a legacy bloated key in session to verify it gets purged
        $uploadResponse = $this->actingAs($admin, 'admin')
            ->withSession(['import_processed_keys' => ['legacy_key' => 2]])
            ->post('/input-data/upload', ['file' => $file]);

        $uploadResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total_rows', 4);

        $this->assertFalse(session()->has('import_processed_keys'));

        $tempPath = $uploadResponse->json('temp_path');
        $keysPath = $tempPath . '.processed-keys.json';

        // Chunk 1 (rows 2-3): valid, writes processed keys to disk, NOT session
        $chunk1 = $this->actingAs($admin, 'admin')
            ->postJson('/input-data/process-chunk', [
                'temp_path' => $tempPath,
                'mode' => 'validate',
                'offset' => 2,
                'limit' => 2,
            ]);

        $chunk1->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('errors', [])
            ->assertJsonPath('valid_count', 2);

        $this->assertFalse(session()->has('import_processed_keys'));
        Storage::disk('local')->assertExists($keysPath);

        // Chunk 2 (rows 4-5): detects duplicate of row 2 across chunks, cleans up keys file on last chunk
        $chunk2 = $this->actingAs($admin, 'admin')
            ->postJson('/input-data/process-chunk', [
                'temp_path' => $tempPath,
                'mode' => 'validate',
                'offset' => 4,
                'limit' => 2,
            ]);

        $chunk2->assertOk()
            ->assertJsonPath('success', true);

        $errors = $chunk2->json('errors');
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Baris 5:', $errors[0]);
        $this->assertStringContainsString('baris ke-2', $errors[0]);

        $this->assertFalse(session()->has('import_processed_keys'));
        Storage::disk('local')->assertMissing($keysPath);
    }

    public function test_chunked_import_saves_all_chunks_and_cleans_up_temp_files_without_session_bloat(): void
    {
        Storage::fake('local');
        Fakultas::create(['nama_fakultas' => 'FEB']);
        $admin = $this->createAdmin();

        $file = $this->createExcelFile([
            $this->makeRow('1401220011', 'Mahasiswa A'),
            $this->makeRow('1401220012', 'Mahasiswa B'),
            $this->makeRow('1401220013', 'Mahasiswa C'),
        ]);

        $uploadResponse = $this->actingAs($admin, 'admin')
            ->post('/input-data/upload', ['file' => $file]);

        $uploadResponse->assertOk()
            ->assertJsonPath('total_rows', 3);

        $tempPath = $uploadResponse->json('temp_path');
        $keysPath = $tempPath . '.processed-keys.json';

        // Import chunk 1 (rows 2-3)
        $import1 = $this->actingAs($admin, 'admin')
            ->postJson('/input-data/process-chunk', [
                'temp_path' => $tempPath,
                'mode' => 'import',
                'offset' => 2,
                'limit' => 2,
            ]);

        $import1->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('valid_count', 2);

        $this->assertFalse(session()->has('import_processed_keys'));
        Storage::disk('local')->assertExists($keysPath);

        // Import chunk 2 (row 4, last chunk)
        $import2 = $this->actingAs($admin, 'admin')
            ->postJson('/input-data/process-chunk', [
                'temp_path' => $tempPath,
                'mode' => 'import',
                'offset' => 4,
                'limit' => 2,
            ]);

        $import2->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('valid_count', 1);

        $this->assertSame(3, DataPlps::count());
        $this->assertSame(1, ImportHistory::count());
        $this->assertSame(3, ImportHistory::first()->rows_count);
        $this->assertFalse(session()->has('import_processed_keys'));
        Storage::disk('local')->assertMissing($tempPath);
        Storage::disk('local')->assertMissing($keysPath);
    }

    public function test_input_data_page_clears_legacy_import_processed_keys_from_session(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->withSession(['import_processed_keys' => ['old_key' => 2]])
            ->get('/input-data')
            ->assertOk();

        $this->assertFalse(session()->has('import_processed_keys'));
    }
}
