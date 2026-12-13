<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Riwayat setiap eksekusi backup manual (1 baris per kali klik "Jalankan").
     * Detail per file tidak disimpan di sini — hanya ringkasan angka,
     * agar tabel tidak tumbuh sampai ratusan ribu baris.
     */
    public function up(): void
    {
        Schema::create('s3_backup_runs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('api_key_id')->nullable()->constrained('api_keys')->nullOnDelete();

            // Cakupan: not_backed_up | failed | all
            $table->string('filter', 32);
            $table->unsignedInteger('limit_count')->default(0);

            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('succeeded')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('skipped')->default(0);

            $table->unsignedInteger('duration_ms')->default(0);

            // Berjalan di UI (web) atau terminal (cli).
            $table->string('source', 16)->default('web');

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('s3_backup_runs');
    }
};
