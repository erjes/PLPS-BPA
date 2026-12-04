-- =============================================================================
-- PLPS-BPA Database Truncate Script (MySQL / MariaDB)
-- =============================================================================
-- Mengosongkan SEMUA tabel dan me-reset AUTO_INCREMENT, KECUALI:
--   - `migrations` : riwayat migrasi Laravel
--   - `admins`     : akun Admin & Super Admin (/login & /care)
--   - `users`      : tabel user default Laravel (web guard)
--   - `fakultas`   : data master fakultas tetap (validasi import Excel)
--
-- Cara menjalankan via MySQL CLI:
--   mysql -u root plps-bpa < database/scripts/truncate.sql
--
-- Atau copy-paste isi file ini di tab SQL phpMyAdmin setelah memilih database
-- `plps-bpa`.
--
-- Catatan:
--   Script ini juga menghapus `sessions`, sehingga user yang sedang login
--   perlu login ulang (akun pada `admins` & `users` tetap aman).
-- =============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- Tabel data transaksi & riwayat
TRUNCATE TABLE `data_plps`;
TRUNCATE TABLE `import_histories`;
TRUNCATE TABLE `export_histories`;

-- Tabel entitas & lookup (fakultas dipertahankan)
TRUNCATE TABLE `mahasiswas`;
TRUNCATE TABLE `prodis`;
TRUNCATE TABLE `sub_programs`;
TRUNCATE TABLE `programs`;
TRUNCATE TABLE `kegiatans`;
TRUNCATE TABLE `mitras`;

-- Tabel sistem Laravel (cache, queue, session, reset token)
TRUNCATE TABLE `password_reset_tokens`;
TRUNCATE TABLE `sessions`;
TRUNCATE TABLE `cache`;
TRUNCATE TABLE `cache_locks`;
TRUNCATE TABLE `jobs`;
TRUNCATE TABLE `job_batches`;
TRUNCATE TABLE `failed_jobs`;

SET FOREIGN_KEY_CHECKS = 1;
