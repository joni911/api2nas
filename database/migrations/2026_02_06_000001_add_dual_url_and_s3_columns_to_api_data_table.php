<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menambahkan kolom untuk menyimpan DUA URL berdampingan:
     *
     *   url_original  -> URL lokal (kondisi sebelum ada S3)
     *   url_s3        -> URL object storage (terisi setelah backup manual)
     *   active_url    -> pilihan: 'original' (default) atau 's3'
     *
     * Kolom lama `url` SENGAJA tidak diubah/dihapus agar kode dan test
     * yang sudah ada tetap berfungsi (zero-downtime, backward compatible).
     */
    public function up(): void
    {
        Schema::table('api_data', function (Blueprint $table) {
            // Dua URL yang berdampingan.
            $table->string('url_original', 2048)->nullable()->after('url');
            $table->string('url_s3', 2048)->nullable()->after('url_original');

            // Pilihan URL mana yang dipakai sistem.
            $table->enum('active_url', ['original', 's3'])->default('original')->after('url_s3');

            // Status backup per file.
            $table->enum('s3_status', ['none', 'pending', 'synced', 'failed', 'skipped'])
                ->default('none')
                ->after('active_url');

            $table->timestamp('s3_synced_at')->nullable()->after('s3_status');
            $table->unsignedTinyInteger('s3_attempts')->default(0)->after('s3_synced_at');
            $table->string('s3_error', 500)->nullable()->after('s3_attempts');

            // Metadata berkas, berguna untuk verifikasi & pelaporan.
            $table->unsignedBigInteger('size_bytes')->nullable()->after('s3_error');
            $table->char('checksum_sha256', 64)->nullable()->after('size_bytes');
        });

        // Backfill: URL yang ada sekarang adalah URL lokal (original).
        DB::table('api_data')
            ->whereNull('url_original')
            ->update(['url_original' => DB::raw('url')]);

        // Index untuk query batch backup & filter UI.
        // Catatan: TIDAK menambah index (api_id, id) — kolom api_id sudah
        // punya index dari foreign key, dan MySQL menolak drop index yang
        // dipakai constraint FK saat rollback.
        Schema::table('api_data', function (Blueprint $table) {
            $table->index('s3_status', 'api_data_s3_status_index');
            $table->index('active_url', 'api_data_active_url_index');
        });
    }

    public function down(): void
    {
        Schema::table('api_data', function (Blueprint $table) {
            $table->dropIndex('api_data_s3_status_index');
            $table->dropIndex('api_data_active_url_index');
        });

        Schema::table('api_data', function (Blueprint $table) {
            $table->dropColumn([
                'url_original',
                'url_s3',
                'active_url',
                's3_status',
                's3_synced_at',
                's3_attempts',
                's3_error',
                'size_bytes',
                'checksum_sha256',
            ]);
        });
    }
};
