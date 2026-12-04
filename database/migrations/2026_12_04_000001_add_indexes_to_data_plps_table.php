<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('data_plps', function (Blueprint $table) {
            $table->index(['nim', 'program_id', 'semester', 'tahun_ajaran'], 'idx_data_plps_duplicate_lookup');
            $table->index('semester_ta', 'idx_data_plps_semester_ta');
            $table->index('tahun_ajaran', 'idx_data_plps_tahun_ajaran');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('data_plps', function (Blueprint $table) {
            $table->dropIndex('idx_data_plps_duplicate_lookup');
            $table->dropIndex('idx_data_plps_semester_ta');
            $table->dropIndex('idx_data_plps_tahun_ajaran');
        });
    }
};
