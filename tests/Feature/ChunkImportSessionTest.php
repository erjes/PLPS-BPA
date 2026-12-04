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
        $statePath = \App\Imports\SpreadsheetRowStore::stateRelativePath($tempPath);

        // Chunk 1 (rows 2-3): valid, writes processed keys to disk state file, NOT session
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
        Storage::disk('local')->assertExists($statePath);

        // Chunk 2 (rows 4-5): detects duplicate of row 2 across chunks while keeping state file for idempotent retry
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
        Storage::disk('local')->assertExists($statePath);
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
        $statePath = \App\Imports\SpreadsheetRowStore::stateRelativePath($tempPath);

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
        Storage::disk('local')->assertExists($statePath);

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
        Storage::disk('local')->assertMissing($statePath);
    }

    public function test_input_data_page_clears_legacy_import_processed_keys_from_session(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->withSession(['import_processed_keys' => ['old_key' => 2]])
            ->get('/input-data')
            ->assertOk()
            ->assertSee('uploadChunkRoute', false)
            ->assertSee('uploadChunkSizeBytes', false);

        $this->assertFalse(session()->has('import_processed_keys'));
    }

    public function test_chunked_file_upload_reassembles_excel_and_supports_validation_and_import(): void
    {
        Storage::fake('local');
        Fakultas::create(['nama_fakultas' => 'FEB']);
        $admin = $this->createAdmin();

        $excelFile = $this->createExcelFile([
            $this->makeRow('1401220101', 'Mahasiswa Chunk 1'),
            $this->makeRow('1401220102', 'Mahasiswa Chunk 2'),
            $this->makeRow('1401220103', 'Mahasiswa Chunk 3'),
        ]);

        $rawBytes = file_get_contents($excelFile->getRealPath());
        $totalSize = strlen($rawBytes);
        $partSize = (int) ceil($totalSize / 3);
        $parts = str_split($rawBytes, max(1, $partSize));
        $totalChunks = count($parts);
        $uploadId = 'upl_test_chunk_001';

        $lastResponse = null;
        foreach ($parts as $index => $chunkData) {
            $tmpPart = tempnam(sys_get_temp_dir(), 'plps_part_');
            file_put_contents($tmpPart, $chunkData);

            $uploadedPart = new UploadedFile(
                $tmpPart,
                "part_{$index}.bin",
                'application/octet-stream',
                null,
                true
            );

            $response = $this->actingAs($admin, 'admin')
                ->post('/input-data/upload-chunk', [
                    'upload_id' => $uploadId,
                    'chunk_index' => $index,
                    'total_chunks' => $totalChunks,
                    'filename' => 'big_dataset.xlsx',
                    'total_size' => $totalSize,
                    'chunk' => $uploadedPart,
                ]);

            $response->assertOk()->assertJsonPath('success', true);

            if ($index < $totalChunks - 1) {
                $response->assertJsonPath('completed', false);
            }

            $lastResponse = $response;
        }

        $lastResponse->assertOk()
            ->assertJsonPath('completed', true)
            ->assertJsonPath('total_rows', 3)
            ->assertJsonPath('filename', 'big_dataset.xlsx');

        $tempPath = $lastResponse->json('temp_path');
        Storage::disk('local')->assertExists($tempPath);

        // Validate + import the assembled file via process-chunk
        $this->actingAs($admin, 'admin')
            ->postJson('/input-data/process-chunk', [
                'temp_path' => $tempPath,
                'mode' => 'validate',
                'offset' => 2,
                'limit' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('errors', [])
            ->assertJsonPath('valid_count', 3);

        $this->actingAs($admin, 'admin')
            ->postJson('/input-data/process-chunk', [
                'temp_path' => $tempPath,
                'mode' => 'import',
                'offset' => 2,
                'limit' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('valid_count', 3);

        $this->assertSame(3, DataPlps::count());
        Storage::disk('local')->assertMissing($tempPath);
    }

    public function test_chunked_file_upload_rejects_unsupported_extension_and_missing_chunks(): void
    {
        Storage::fake('local');
        $admin = $this->createAdmin();

        $tmpPart = tempnam(sys_get_temp_dir(), 'plps_part_');
        file_put_contents($tmpPart, 'dummy content');

        $partFile = new UploadedFile($tmpPart, 'part_0.bin', 'application/octet-stream', null, true);

        // Unsupported extension
        $this->actingAs($admin, 'admin')
            ->postJson('/input-data/upload-chunk', [
                'upload_id' => 'upl_bad_ext_001',
                'chunk_index' => 0,
                'total_chunks' => 1,
                'filename' => 'malicious.exe',
                'total_size' => 13,
                'chunk' => $partFile,
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // Final chunk sent without chunk 0
        $tmpPart2 = tempnam(sys_get_temp_dir(), 'plps_part_');
        file_put_contents($tmpPart2, 'second half');
        $partFile2 = new UploadedFile($tmpPart2, 'part_1.bin', 'application/octet-stream', null, true);

        $this->actingAs($admin, 'admin')
            ->postJson('/input-data/upload-chunk', [
                'upload_id' => 'upl_missing_001',
                'chunk_index' => 1,
                'total_chunks' => 2,
                'filename' => 'incomplete.xlsx',
                'total_size' => 24,
                'chunk' => $partFile2,
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }
}
