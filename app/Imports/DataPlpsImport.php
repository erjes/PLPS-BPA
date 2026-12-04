<?php

namespace App\Imports;

use App\Models\DataPlps;
use App\Models\Fakultas;
use App\Models\Kegiatan;
use App\Models\Mahasiswa;
use App\Models\Mitra;
use App\Models\Prodi;
use App\Models\Program;
use App\Models\SubProgram;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithStartRow;

class DataPlpsImport implements ToCollection, WithChunkReading, WithStartRow
{
    public $errors = [];

    public $validateOnly = false;

    public $validRowCount = 0;

    public $processedKeys = [];

    public $isChunk = false;

    public $currentRow = 2; // Default starting row when using WithStartRow

    private const BATCH_SIZE = 500;

    public function __construct(bool $validateOnly = false, bool $isChunk = false, array $processedKeys = [])
    {
        $this->validateOnly = $validateOnly;
        $this->isChunk = $isChunk;
        $this->processedKeys = $processedKeys;
    }

    /**
     * Mapping kolom Excel (0-indexed):
     * 0: Program           (e.g. "Asistensi Mengajar")
     * 1: Sub Program        (e.g. "Kampus Mengajar")
     * 2: Fakultas           (e.g. "FEB")
     * 3: Program Studi      (e.g. "S1 Manajemen")
     * 4: NIM                (e.g. "1401184350")
     * 5: Nama Mahasiswa     (e.g. "ADZRA HELGA ENGRASIA GUSHENDRI")
     * 6: Tahun Ajaran       (e.g. "2020/2021")
     * 7: Semester           (e.g. "GENAP")
     * 8: Semester TA        (e.g. "2020/2021 S2")
     * 9: Program Kegiatan   (e.g. "Marketing Communications")
     * 10: Penyelenggara     (e.g. "Eksternal")
     * 11: Mitra             (e.g. "Kementerian Pendidikan, Kebudayaan, Riset, dan Teknologi...")
     * 12: Dosen Pembimbing  (e.g. "TRIAJI PRIO PRATOMO")
     * 13: Jumlah SKS        (e.g. 20)
     */
    public function collection(Collection $rows)
    {
        $programInputs = [];
        $nims = [];

        foreach ($rows as $index => $row) {
            if ($this->isChunk && $index == 1) {
                continue;
            }

            $program = $this->normalize($row[0] ?? '');
            if ($program !== '') {
                $programInputs[mb_strtolower($program)] = true;
            }

            $nim = preg_replace('/[^0-9]/', '', (string) ($row[4] ?? ''));
            if ($nim !== '') {
                $nims[$nim] = true;
            }
        }

        $nims = array_keys($nims);
        $lowerProgramInputs = array_keys($programInputs);

        // Read-only caches needed for both validation and import
        $allFakultas = Fakultas::all();
        $fakultasCache = $allFakultas->keyBy(fn ($item) => mb_strtolower($item->nama_fakultas));
        $validFakultasLabel = $allFakultas->pluck('nama_fakultas')->implode(', ');

        $programCache = empty($lowerProgramInputs)
            ? collect()
            : Program::whereIn(DB::raw('LOWER(nama_program)'), $lowerProgramInputs)
                ->get()
                ->keyBy(fn ($item) => mb_strtolower($item->nama_program));

        $existingPlps = [];
        if (! empty($nims)) {
            $programIdToLower = $programCache->mapWithKeys(fn ($item, $lower) => [$item->id => $lower]);

            foreach (array_chunk($nims, self::BATCH_SIZE) as $nimChunk) {
                $records = DataPlps::whereIn('nim', $nimChunk)
                    ->select('nim', 'program_id', 'semester', 'tahun_ajaran')
                    ->get();

                foreach ($records as $item) {
                    $lowerProg = $programIdToLower->get($item->program_id);
                    if ($lowerProg !== null) {
                        $existingPlps["{$item->nim}_{$lowerProg}_{$item->semester}_{$item->tahun_ajaran}"] = true;
                    }
                }
            }
        }

        $parsedRows = [];
        $validSemesters = ['GANJIL', 'GENAP'];

        foreach ($rows as $index => $row) {
            if ($this->isChunk) {
                $line = $index; // Exact Excel row number
                if ($line == 1) {
                    continue;
                }
            } else {
                $line = $this->currentRow++;
            }

            try {
                // === NORMALISASI INPUT ===
                $programInput = $this->normalize($row[0] ?? '');
                $subProgramInput = $this->normalize($row[1] ?? '');
                $fakultasInput = $this->normalizeUpper($row[2] ?? '');
                if ($fakultasInput === 'FKB') {
                    $fakultasInput = 'FKS';
                }
                $prodiInput = $this->normalize($row[3] ?? '');
                $nimInput = preg_replace('/[^0-9]/', '', (string) ($row[4] ?? ''));
                $namaInput = $this->normalize($row[5] ?? '');
                $tahunAjaranInput = trim((string) ($row[6] ?? ''));
                $semesterInput = $this->normalizeUpper($row[7] ?? '');
                $semesterTaInput = trim((string) ($row[8] ?? ''));
                $kegiatanInput = $this->normalize($row[9] ?? '');
                $penyelenggaraInput = $this->normalize($row[10] ?? '');
                $mitraInput = $this->normalize($row[11] ?? '');
                $dosenInput = $this->normalize($row[12] ?? '');
                $sksInput = trim((string) ($row[13] ?? ''));

                // === DETEKSI BARIS KOSONG ===
                if (
                    $programInput === '' &&
                    $subProgramInput === '' &&
                    $fakultasInput === '' &&
                    $prodiInput === '' &&
                    $nimInput === '' &&
                    $namaInput === '' &&
                    $tahunAjaranInput === '' &&
                    $semesterInput === '' &&
                    $kegiatanInput === '' &&
                    $mitraInput === ''
                ) {
                    continue;
                }

                // === VALIDASI WAJIB ===
                if ($nimInput === '') {
                    throw new Exception('Kolom E (NIM) tidak boleh kosong.');
                }
                if (! is_numeric($nimInput)) {
                    throw new Exception("Kolom E (NIM) harus berupa angka. Ditemukan: \"{$nimInput}\"");
                }
                if ($namaInput === '') {
                    throw new Exception('Kolom F (Nama Mahasiswa) tidak boleh kosong.');
                }
                if ($sksInput === '' || ! is_numeric($sksInput) || (int) $sksInput < 0) {
                    throw new Exception("Kolom N (Jumlah SKS) harus berupa angka >= 0. Ditemukan: \"{$sksInput}\"");
                }

                // === VALIDASI ENUM: Semester ===
                if (! in_array($semesterInput, $validSemesters, true)) {
                    throw new Exception("Kolom H (Semester) harus berisi GANJIL atau GENAP. Ditemukan: \"{$semesterInput}\"");
                }

                // === VALIDASI ENUM: Penyelenggara ===
                $penyelenggaraNormalized = $this->validatePenyelenggara($penyelenggaraInput);

                // === VALIDASI FAKULTAS ===
                $lowerFakultas = mb_strtolower($fakultasInput);
                $fakultas = $fakultasCache->get($lowerFakultas);
                if (! $fakultas) {
                    throw new Exception("Kolom C (Fakultas) \"{$fakultasInput}\" tidak valid. Pilihan yang tersedia: {$validFakultasLabel}");
                }

                if ($prodiInput === '') {
                    throw new Exception('Kolom D (Program Studi) tidak boleh kosong.');
                }
                if ($programInput === '') {
                    throw new Exception('Kolom A (Program) tidak boleh kosong.');
                }
                if ($mitraInput === '') {
                    throw new Exception('Kolom L (Mitra) tidak boleh kosong.');
                }

                // === CEK DUPLIKAT ===
                $lowerProgram = mb_strtolower($programInput);
                $duplicateKey = "{$nimInput}_{$lowerProgram}_{$semesterInput}_{$tahunAjaranInput}";

                if (isset($this->processedKeys[$duplicateKey])) {
                    throw new Exception("Data duplikat di dalam file Excel pada baris ke-{$this->processedKeys[$duplicateKey]} (NIM: {$nimInput}, Program: {$programInput}, Semester: {$semesterInput}, TA: {$tahunAjaranInput})");
                }
                $this->processedKeys[$duplicateKey] = $line;

                if (isset($existingPlps[$duplicateKey])) {
                    throw new Exception("Data ini sudah ada di database (NIM: {$nimInput}, Program: {$programInput}, Semester: {$semesterInput}, TA: {$tahunAjaranInput})");
                }

                $this->validRowCount++;

                if (! $this->validateOnly) {
                    $parsedRows[] = [
                        'line' => $line,
                        'program' => $programInput,
                        'lower_program' => $lowerProgram,
                        'sub_program' => $subProgramInput,
                        'lower_sub_program' => mb_strtolower($subProgramInput),
                        'fakultas_id' => $fakultas->id,
                        'prodi' => $prodiInput,
                        'lower_prodi' => mb_strtolower($prodiInput),
                        'nim' => $nimInput,
                        'nama' => $namaInput,
                        'tahun_ajaran' => $tahunAjaranInput,
                        'semester' => $semesterInput,
                        'semester_ta' => $semesterTaInput,
                        'kegiatan' => $kegiatanInput,
                        'lower_kegiatan' => $kegiatanInput !== '' ? mb_strtolower($kegiatanInput) : null,
                        'penyelenggara' => $penyelenggaraNormalized,
                        'mitra' => $mitraInput,
                        'lower_mitra' => mb_strtolower($mitraInput),
                        'dosen_pembimbing' => $dosenInput !== '' ? $dosenInput : null,
                        'sks' => (int) $sksInput,
                    ];
                }
            } catch (Exception $e) {
                $this->errors[] = "Baris {$line}: ".$e->getMessage();
            }
        }

        if (count($this->errors) > 0) {
            throw new Exception(implode("\n", $this->errors));
        }

        // Validation mode is strictly read-only: zero DB writes.
        if ($this->validateOnly || empty($parsedRows)) {
            return;
        }

        // === BULK PERSISTENCE INSIDE SINGLE TRANSACTION ===
        DB::transaction(function () use ($parsedRows, $programCache) {
            $now = now()->toDateTimeString();

            // 1. Programs
            $programMap = $this->syncSimpleLookup(
                Program::class,
                'nama_program',
                $parsedRows,
                'program',
                'lower_program',
                $now,
                $programCache
            );

            // 2. SubPrograms (scoped to program_id)
            $subProgramMap = $this->syncScopedLookup(
                SubProgram::class,
                'nama_sub_program',
                'program_id',
                $parsedRows,
                'sub_program',
                'lower_sub_program',
                fn (array $r) => $programMap[$r['lower_program']],
                $now
            );

            // 3. Prodis (scoped to fakultas_id)
            $prodiMap = $this->syncScopedLookup(
                Prodi::class,
                'nama_prodi',
                'fakultas_id',
                $parsedRows,
                'prodi',
                'lower_prodi',
                fn (array $r) => $r['fakultas_id'],
                $now
            );

            // 4. Kegiatans (nullable)
            $kegiatanMap = $this->syncSimpleLookup(
                Kegiatan::class,
                'nama_kegiatan',
                $parsedRows,
                'kegiatan',
                'lower_kegiatan',
                $now
            );

            // 5. Mitras
            $mitraMap = $this->syncSimpleLookup(
                Mitra::class,
                'nama_mitra',
                $parsedRows,
                'mitra',
                'lower_mitra',
                $now
            );

            // 6. Mahasiswas (bulk upsert by NIM, latest row in chunk wins)
            $mahasiswaByNim = [];
            foreach ($parsedRows as $r) {
                $prodiId = $prodiMap[$r['fakultas_id'].'|'.$r['lower_prodi']];
                $mahasiswaByNim[$r['nim']] = [
                    'nim' => $r['nim'],
                    'nama' => $r['nama'],
                    'prodi_id' => $prodiId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk(array_values($mahasiswaByNim), self::BATCH_SIZE) as $batch) {
                Mahasiswa::upsert($batch, ['nim'], ['nama', 'prodi_id', 'updated_at']);
            }

            // 7. DataPlps (bulk insert)
            $dataPlpsBatch = [];
            foreach ($parsedRows as $r) {
                $programId = $programMap[$r['lower_program']];
                $subProgramId = $subProgramMap[$programId.'|'.$r['lower_sub_program']];
                $kegiatanId = $r['lower_kegiatan'] !== null ? ($kegiatanMap[$r['lower_kegiatan']] ?? null) : null;
                $mitraId = $mitraMap[$r['lower_mitra']];

                $dataPlpsBatch[] = [
                    'program_id' => $programId,
                    'sub_program_id' => $subProgramId,
                    'nim' => $r['nim'],
                    'kegiatan_id' => $kegiatanId,
                    'mitra_id' => $mitraId,
                    'sks' => $r['sks'],
                    'semester' => $r['semester'],
                    'tahun_ajaran' => $r['tahun_ajaran'],
                    'semester_ta' => $r['semester_ta'],
                    'penyelenggara' => $r['penyelenggara'],
                    'dosen_pembimbing' => $r['dosen_pembimbing'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($dataPlpsBatch, self::BATCH_SIZE) as $batch) {
                DataPlps::insert($batch);
            }
        });
    }

    /**
     * Bulk sync a single-column unique lookup table (Program, Kegiatan, Mitra).
     * Returns map: [lower_name => id].
     */
    private function syncSimpleLookup(
        string $modelClass,
        string $column,
        array $parsedRows,
        string $valueKey,
        string $lowerKey,
        string $now,
        ?Collection $preloadedCache = null
    ): array {
        $distinctValues = [];
        foreach ($parsedRows as $r) {
            $lower = $r[$lowerKey];
            if ($lower === null) {
                continue;
            }
            if (! isset($distinctValues[$lower])) {
                $distinctValues[$lower] = $r[$valueKey];
            }
        }

        if (empty($distinctValues)) {
            return [];
        }

        $idMap = [];
        if ($preloadedCache !== null) {
            foreach ($preloadedCache as $lower => $model) {
                $idMap[$lower] = $model->id;
            }
        } else {
            foreach (array_chunk(array_keys($distinctValues), self::BATCH_SIZE) as $chunk) {
                $found = $modelClass::whereIn(DB::raw("LOWER({$column})"), $chunk)->get();
                foreach ($found as $model) {
                    $idMap[mb_strtolower($model->{$column})] = $model->id;
                }
            }
        }

        $missing = [];
        foreach ($distinctValues as $lower => $original) {
            if (! isset($idMap[$lower])) {
                $missing[$lower] = [
                    $column => $original,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (! empty($missing)) {
            foreach (array_chunk(array_values($missing), self::BATCH_SIZE) as $batch) {
                $modelClass::insertOrIgnore($batch);
            }

            foreach (array_chunk(array_keys($missing), self::BATCH_SIZE) as $chunk) {
                $reloaded = $modelClass::whereIn(DB::raw("LOWER({$column})"), $chunk)->get();
                foreach ($reloaded as $model) {
                    $idMap[mb_strtolower($model->{$column})] = $model->id;
                }
            }

            // Fallback for DB collation edge cases (e.g. accent-insensitive unique matches)
            foreach ($missing as $lower => $payload) {
                if (! isset($idMap[$lower])) {
                    $fallback = $modelClass::where($column, $payload[$column])->first();
                    if ($fallback) {
                        $idMap[$lower] = $fallback->id;
                    }
                }
            }
        }

        return $idMap;
    }

    /**
     * Bulk sync a parent-scoped unique lookup table (SubProgram, Prodi).
     * Returns map: ["{parentId}|{lower_name}" => id].
     */
    private function syncScopedLookup(
        string $modelClass,
        string $column,
        string $parentColumn,
        array $parsedRows,
        string $valueKey,
        string $lowerKey,
        callable $resolveParentId,
        string $now
    ): array {
        $distinctPairs = [];
        $lowerNames = [];
        foreach ($parsedRows as $r) {
            $parentId = $resolveParentId($r);
            $lower = $r[$lowerKey];
            $compositeKey = $parentId.'|'.$lower;
            if (! isset($distinctPairs[$compositeKey])) {
                $distinctPairs[$compositeKey] = [
                    'parent_id' => $parentId,
                    'value' => $r[$valueKey],
                    'lower' => $lower,
                ];
                $lowerNames[$lower] = true;
            }
        }

        if (empty($distinctPairs)) {
            return [];
        }

        $idMap = [];
        foreach (array_chunk(array_keys($lowerNames), self::BATCH_SIZE) as $chunk) {
            $found = $modelClass::whereIn(DB::raw("LOWER({$column})"), $chunk)->get();
            foreach ($found as $model) {
                $idMap[$model->{$parentColumn}.'|'.mb_strtolower($model->{$column})] = $model->id;
            }
        }

        $missing = [];
        $missingLowers = [];
        foreach ($distinctPairs as $compositeKey => $pair) {
            if (! isset($idMap[$compositeKey])) {
                $missing[$compositeKey] = [
                    $column => $pair['value'],
                    $parentColumn => $pair['parent_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $missingLowers[$pair['lower']] = true;
            }
        }

        if (! empty($missing)) {
            foreach (array_chunk(array_values($missing), self::BATCH_SIZE) as $batch) {
                $modelClass::insertOrIgnore($batch);
            }

            foreach (array_chunk(array_keys($missingLowers), self::BATCH_SIZE) as $chunk) {
                $reloaded = $modelClass::whereIn(DB::raw("LOWER({$column})"), $chunk)->get();
                foreach ($reloaded as $model) {
                    $idMap[$model->{$parentColumn}.'|'.mb_strtolower($model->{$column})] = $model->id;
                }
            }

            foreach ($missing as $compositeKey => $payload) {
                if (! isset($idMap[$compositeKey])) {
                    $fallback = $modelClass::where($parentColumn, $payload[$parentColumn])
                        ->where($column, $payload[$column])
                        ->first();
                    if ($fallback) {
                        $idMap[$compositeKey] = $fallback->id;
                    }
                }
            }
        }

        return $idMap;
    }

    // =============================================
    // CHUNKING CONFIGURATION
    // =============================================
    public function chunkSize(): int
    {
        return 1000;
    }

    public function startRow(): int
    {
        return 2; // Skip header row
    }

    // =============================================
    // HELPER METHODS
    // =============================================
    /**
     * Trim whitespace dan normalize string (leading/trailing spaces, double spaces).
     */
    private function normalize($value): string
    {
        if ($value === null) {
            return '';
        }
        $value = (string) $value;
        // Replace all unicode spaces (including NBSP \xc2\xa0) and control chars with standard space
        $value = preg_replace('/[\pZ\pC]+/u', ' ', $value);

        return trim($value);
    }

    /**
     * Normalize dan uppercase.
     */
    private function normalizeUpper($value): string
    {
        return mb_strtoupper($this->normalize($value));
    }

    /**
     * Validasi Penyelenggara (enum: Eksternal/Internal).
     * Case-insensitive match, return format baku.
     */
    private function validatePenyelenggara(string $input): string
    {
        $map = [
            'eksternal' => 'Eksternal',
            'internal' => 'Internal',
        ];
        $key = mb_strtolower($input);
        if (isset($map[$key])) {
            return $map[$key];
        }
        throw new Exception(
            "Kolom K (Penyelenggara) \"{$input}\" tidak valid. Nilai yang valid hanya: Eksternal atau Internal."
        );
    }
}
