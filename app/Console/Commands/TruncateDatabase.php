<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TruncateDatabase extends Command
{
    /**
     * Tabel yang selalu dipertahankan secara default:
     * - migrations : catatan migrasi Laravel
     * - admins     : akun Admin & Super Admin (/login & /care)
     * - users      : tabel user default Laravel (web guard)
     * - fakultas   : data master fakultas tetap (validasi import)
     *
     * @var list<string>
     */
    private const DEFAULT_PROTECTED_TABLES = [
        'migrations',
        'admins',
        'users',
        'fakultas',
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'db:truncate
                            {--force : Jalankan tanpa konfirmasi (wajib jika APP_ENV=production)}
                            {--dry-run : Pratinjau tabel dan jumlah baris tanpa menghapus data}
                            {--keep=* : Tambahan nama tabel yang ingin dipertahankan (contoh: --keep=prodis)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Truncate semua tabel database kecuali migrations, fakultas, dan tabel user yang bisa login (admins, users)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $prefix = $connection->getTablePrefix();

        $currentSchema = $schema->getCurrentSchemaName();

        $allTables = collect($schema->getTables($currentSchema))
            ->pluck('name')
            ->filter(fn (string $table) => ! str_starts_with($table, 'sqlite_'))
            ->map(function (string $table) use ($prefix) {
                if ($prefix !== '' && str_starts_with($table, $prefix)) {
                    return substr($table, strlen($prefix));
                }

                return $table;
            })
            ->sort()
            ->values();

        if ($allTables->isEmpty()) {
            $this->warn('Tidak ada tabel yang ditemukan pada koneksi database aktif.');

            return self::SUCCESS;
        }

        $extraKeep = collect((array) $this->option('keep'))
            ->flatMap(fn (string $value) => explode(',', $value))
            ->map(fn (string $table) => trim($table))
            ->filter()
            ->unique()
            ->values();

        $unknownKeep = $extraKeep->diff($allTables);
        if ($unknownKeep->isNotEmpty()) {
            $this->warn('Tabel pada --keep tidak ditemukan: '.$unknownKeep->implode(', '));
        }

        $protectedTables = collect(self::DEFAULT_PROTECTED_TABLES)
            ->merge($extraKeep)
            ->unique()
            ->values();

        $tablesToTruncate = $allTables->reject(
            fn (string $table) => $protectedTables->contains($table)
        )->values();

        $keptTables = $allTables->filter(
            fn (string $table) => $protectedTables->contains($table)
        )->values();

        $databaseName = (string) ($connection->getDatabaseName() ?: config('database.default'));
        $driverName = $connection->getDriverName();

        $this->newLine();
        $this->line("<fg=cyan>Database:</> {$databaseName} ({$driverName})");

        if ($tablesToTruncate->isEmpty()) {
            $this->info('Tidak ada tabel yang perlu di-truncate.');

            return self::SUCCESS;
        }

        $truncateRows = $tablesToTruncate->map(fn (string $table) => [
            'table' => $table,
            'rows' => $connection->table($table)->count(),
            'action' => '<fg=red>TRUNCATE</>',
        ]);

        $keptRows = $keptTables->map(fn (string $table) => [
            'table' => $table,
            'rows' => $connection->table($table)->count(),
            'action' => '<fg=green>KEEP</>',
        ]);

        $this->table(
            ['Tabel', 'Jumlah Baris', 'Aksi'],
            $truncateRows->merge($keptRows)->all()
        );

        if ($this->option('dry-run')) {
            $this->info('[DRY RUN] Tidak ada data yang dihapus.');

            return self::SUCCESS;
        }

        if ($this->laravel->isProduction() && ! $this->option('force')) {
            $this->error('Aplikasi berjalan di environment production! Tambahkan flag --force jika Anda yakin ingin melakukan truncate.');

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $confirmed = $this->confirm(
                "Yakin ingin me-truncate {$tablesToTruncate->count()} tabel di database '{$databaseName}'? Data tidak dapat dikembalikan!",
                false
            );

            if (! $confirmed) {
                $this->comment('Operasi truncate dibatalkan.');

                return self::SUCCESS;
            }
        }

        $orderedTablesToTruncate = $this->sortTablesForTruncation($tablesToTruncate, $schema, $prefix);

        $startedAt = microtime(true);

        $schema->disableForeignKeyConstraints();

        try {
            foreach ($orderedTablesToTruncate as $table) {
                $connection->table($table)->truncate();
            }
        } finally {
            $schema->enableForeignKeyConstraints();
        }

        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        $this->info("Berhasil me-truncate {$tablesToTruncate->count()} tabel dalam {$elapsedMs} ms.");
        $this->line('Tabel dipertahankan: '.$keptTables->implode(', '));

        return self::SUCCESS;
    }

    /**
     * Urutkan tabel sehingga tabel anak (yang memiliki foreign key) di-truncate
     * lebih dulu sebelum tabel induknya.
     *
     * @param  Collection<int, string>  $tables
     * @return Collection<int, string>
     */
    private function sortTablesForTruncation(Collection $tables, SchemaBuilder $schema, string $prefix): Collection
    {
        $tableList = $tables->values()->all();
        $tableSet = array_flip($tableList);

        // referencedByCount[parent] = jumlah tabel anak yang merujuk ke parent
        $referencedByCount = array_fill_keys($tableList, 0);
        // parentsOf[child] = daftar tabel induk yang dirujuk oleh child
        $parentsOf = array_fill_keys($tableList, []);

        foreach ($tableList as $table) {
            foreach ($schema->getForeignKeys($table) as $fk) {
                $foreignTable = (string) ($fk['foreign_table'] ?? '');

                if (str_contains($foreignTable, '.')) {
                    $foreignTable = substr($foreignTable, strrpos($foreignTable, '.') + 1);
                }

                if ($prefix !== '' && str_starts_with($foreignTable, $prefix)) {
                    $foreignTable = substr($foreignTable, strlen($prefix));
                }

                if ($foreignTable === '' || $foreignTable === $table || ! isset($tableSet[$foreignTable])) {
                    continue;
                }

                if (! in_array($foreignTable, $parentsOf[$table], true)) {
                    $parentsOf[$table][] = $foreignTable;
                    $referencedByCount[$foreignTable]++;
                }
            }
        }

        $ready = [];
        foreach ($referencedByCount as $table => $count) {
            if ($count === 0) {
                $ready[] = $table;
            }
        }
        sort($ready);

        $ordered = [];
        while ($ready !== []) {
            $current = array_shift($ready);
            $ordered[] = $current;

            foreach ($parentsOf[$current] as $parent) {
                $referencedByCount[$parent]--;
                if ($referencedByCount[$parent] === 0) {
                    $ready[] = $parent;
                    sort($ready);
                }
            }
        }

        // Jika ada siklus foreign key, tambahkan sisa tabel di akhir (tetap aman karena FK checks dimatikan)
        foreach ($tableList as $table) {
            if (! in_array($table, $ordered, true)) {
                $ordered[] = $table;
            }
        }

        return collect($ordered);
    }
}
