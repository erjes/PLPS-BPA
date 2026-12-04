<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Maksimal Ukuran File Import (MB)
    |--------------------------------------------------------------------------
    |
    | Ukuran total maksimal file Excel (.xlsx/.csv) yang boleh diunggah.
    | Karena upload dilakukan per potongan (chunk), batas ini tetap bisa
    | bekerja meskipun php.ini server memiliki upload_max_filesize /
    | post_max_size yang kecil (mis. default 2M / 8M).
    |
    */

    'max_file_size_mb' => (int) env('IMPORT_MAX_FILE_SIZE_MB', 50),

    /*
    |--------------------------------------------------------------------------
    | Ukuran Potongan Upload (KB)
    |--------------------------------------------------------------------------
    |
    | Ukuran setiap potongan file yang dikirim dari browser ke server.
    | Nilai ini otomatis diturunkan bila batas PHP server (upload_max_filesize
    | / post_max_size) lebih kecil daripada nilai konfigurasi ini.
    |
    */

    'upload_chunk_size_kb' => (int) env('IMPORT_UPLOAD_CHUNK_SIZE_KB', 1024),

    /*
    |--------------------------------------------------------------------------
    | Ukuran Chunk Baris Validasi & Import
    |--------------------------------------------------------------------------
    |
    | Jumlah baris spreadsheet yang diproses dalam satu request AJAX.
    |
    */

    'row_chunk_size' => (int) env('IMPORT_ROW_CHUNK_SIZE', 1000),

    /*
    |--------------------------------------------------------------------------
    | Batas Memori & Waktu Eksekusi Import
    |--------------------------------------------------------------------------
    |
    | Nilai ini diterapkan lewat ini_set() / set_time_limit() pada endpoint
    | upload dan pemrosesan chunk agar file Excel besar tidak gagal karena
    | batas default memory_limit (128M) atau max_execution_time (30s).
    |
    */

    'memory_limit' => env('IMPORT_MEMORY_LIMIT', '512M'),
    'max_execution_time' => (int) env('IMPORT_MAX_EXECUTION_TIME', 300),

];
