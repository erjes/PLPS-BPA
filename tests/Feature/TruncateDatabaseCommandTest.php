<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TruncateDatabaseCommandTest extends TestCase
{
    use RefreshDatabase;

    private function seedSampleData(): void
    {
        $now = now();

        $admin = Admin::create([
            'email' => 'super@example.com',
            'username' => 'superadmin',
            'password' => Hash::make('Secret123!'),
            'role' => 'super_admin',
        ]);

        User::factory()->create([
            'name' => 'Login User',
            'email' => 'user@example.com',
        ]);

        $fakultasId = DB::table('fakultas')->insertGetId([
            'nama_fakultas' => 'FIF',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $prodiId = DB::table('prodis')->insertGetId([
            'nama_prodi' => 'S1 Informatika',
            'fakultas_id' => $fakultasId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('mahasiswas')->insert([
            'nim' => '1301210001',
            'nama' => 'Budi Santoso',
            'prodi_id' => $prodiId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $programId = DB::table('programs')->insertGetId([
            'nama_program' => 'MBKM',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $subProgramId = DB::table('sub_programs')->insertGetId([
            'nama_sub_program' => 'Magang',
            'program_id' => $programId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $kegiatanId = DB::table('kegiatans')->insertGetId([
            'nama_kegiatan' => 'Magang Industri',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $mitraId = DB::table('mitras')->insertGetId([
            'nama_mitra' => 'PT Contoh',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('data_plps')->insert([
            'program_id' => $programId,
            'sub_program_id' => $subProgramId,
            'nim' => '1301210001',
            'kegiatan_id' => $kegiatanId,
            'mitra_id' => $mitraId,
            'sks' => 20,
            'semester' => 'GANJIL',
            'tahun_ajaran' => '2025/2026',
            'semester_ta' => '2025/2026 S1',
            'penyelenggara' => 'Eksternal',
            'dosen_pembimbing' => 'Dr. Dosen',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('import_histories')->insert([
            'filename' => 'import.xlsx',
            'admin_id' => $admin->id_admin,
            'rows_count' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('export_histories')->insert([
            'admin_id' => $admin->id_admin,
            'filename' => 'export.xlsx',
            'path' => 'exports/export.xlsx',
            'disk' => 'public',
            'format' => 'xlsx',
            'status' => 'completed',
            'total_rows' => 1,
            'processed_rows' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('cache')->insert([
            'key' => 'sample_key',
            'value' => 'sample_value',
            'expiration' => time() + 3600,
        ]);

        DB::table('sessions')->insert([
            'id' => 'sess_1',
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);
    }

    public function test_truncates_all_tables_except_migrations_fakultas_and_login_tables(): void
    {
        $this->seedSampleData();
        $migrationsCount = DB::table('migrations')->count();

        $this->artisan('db:truncate', ['--force' => true])
            ->assertExitCode(0);

        // Protected tables must remain intact
        $this->assertDatabaseCount('admins', 1);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('fakultas', 1);
        $this->assertSame($migrationsCount, DB::table('migrations')->count());

        // All other tables must be truncated
        foreach ([
            'data_plps',
            'mahasiswas',
            'prodis',
            'sub_programs',
            'programs',
            'kegiatans',
            'mitras',
            'import_histories',
            'export_histories',
            'cache',
            'sessions',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_dry_run_does_not_delete_any_data(): void
    {
        $this->seedSampleData();

        $this->artisan('db:truncate', ['--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN]')
            ->assertExitCode(0);

        $this->assertDatabaseCount('admins', 1);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('data_plps', 1);
        $this->assertDatabaseCount('fakultas', 1);
        $this->assertDatabaseCount('cache', 1);
    }

    public function test_keep_option_preserves_additional_tables(): void
    {
        $this->seedSampleData();

        $this->artisan('db:truncate', [
            '--force' => true,
            '--keep' => ['programs', 'prodis'],
        ])->assertExitCode(0);

        $this->assertDatabaseCount('admins', 1);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('fakultas', 1);
        $this->assertDatabaseCount('programs', 1);
        $this->assertDatabaseCount('prodis', 1);
        $this->assertDatabaseCount('data_plps', 0);
        $this->assertDatabaseCount('mahasiswas', 0);
    }

    public function test_cancels_when_confirmation_is_declined(): void
    {
        $this->seedSampleData();

        $this->artisan('db:truncate')
            ->expectsConfirmation(
                "Yakin ingin me-truncate 16 tabel di database ':memory:'? Data tidak dapat dikembalikan!",
                'no'
            )
            ->expectsOutputToContain('dibatalkan')
            ->assertExitCode(0);

        $this->assertDatabaseCount('data_plps', 1);
        $this->assertDatabaseCount('fakultas', 1);
    }
}
